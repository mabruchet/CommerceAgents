<?php

declare(strict_types=1);

namespace CommerceAgents\Tests\Tool\Approval;

use CommerceAgents\Agent\Tool\ToolContext;
use CommerceAgents\Model\AgentReviewReplyQuery;
use CommerceAgents\Service\Approval\ToolApprovals;
use CommerceAgents\Service\ModuleAvailabilityInterface;
use CommerceAgents\Tests\Support\ToolTestContext;
use CommerceAgents\Tool\Admin\DraftReviewReplyTool;
use CommerceAgents\Tool\Admin\Gateway\ReviewsGatewayInterface;
use Thelia\Domain\Ai\AiActorType;
use Thelia\Domain\Ai\Tool\AiApprovedChange;
use Thelia\Domain\Ai\Tool\Exception\AiStaleChangeException;
use Thelia\Domain\Ai\Tool\Exception\AiToolFailedException;

/**
 * A reply to a review is stored only on approval; the review is looked up again then. The Comment module is not
 * installed in the test shop, so the reviews come from a stand-in.
 */
final class ReviewReplyApprovalTest extends ApprovedToolTestCase
{
    private const REVIEW_ID = 987001;

    private bool $reviewExists = true;

    private function tool(bool $commentActive = true): DraftReviewReplyTool
    {
        $exists = &$this->reviewExists;
        $reviews = new class($exists) implements ReviewsGatewayInterface {
            public function __construct(private bool &$exists)
            {
            }

            public function getProductReviews(bool $onlyWithoutReply, int $limit, ToolContext $ctx): array
            {
                return [];
            }

            public function findReview(int $commentId): ?array
            {
                return $this->exists ? ['id' => 987001, 'productRef' => 'REF-1', 'productTitle' => null, 'rating' => 2, 'title' => null, 'content' => 'Too slow', 'author' => 'Jean', 'createdAt' => null, 'hasReply' => false] : null;
            }
        };
        $modules = new class($commentActive) implements ModuleAvailabilityInterface {
            public function __construct(private readonly bool $active)
            {
            }

            public function isActive(string $moduleCode): bool
            {
                return $this->active;
            }
        };

        return new DraftReviewReplyTool($reviews, $modules, $this->getService(ToolApprovals::class));
    }

    private function change(DraftReviewReplyTool $tool, int $approvalId = 4242): AiApprovedChange
    {
        $proposal = $tool->propose(['review_id' => self::REVIEW_ID, 'reply' => 'Sorry about that.'], ToolTestContext::admin());

        return new AiApprovedChange($approvalId, DraftReviewReplyTool::TOOL_NAME, $proposal->target, [], $proposal->before, $proposal->after, 77, AiActorType::Admin);
    }

    private function stored(): int
    {
        return AgentReviewReplyQuery::create()->filterByCommentId(self::REVIEW_ID)->count();
    }

    public function testTheProposalStoresNothingAndTheApprovalStoresTheReplyOnce(): void
    {
        $tool = $this->tool();
        $change = $this->change($tool);

        self::assertSame(0, $this->stored());
        self::assertSame('Too slow', $change->before['content']);

        $tool->apply($change);

        $reply = AgentReviewReplyQuery::create()->filterByCommentId(self::REVIEW_ID)->findOne();
        self::assertSame('Sorry about that.', $reply->getContent());
        self::assertSame(4242, $reply->getApprovalId());
        self::assertSame(77, $reply->getAdminId());
    }

    public function testAReplyApprovedMeanwhileMakesTheSecondApprovalFail(): void
    {
        $tool = $this->tool();
        $change = $this->change($tool);
        $tool->apply($change);

        $this->expectException(AiStaleChangeException::class);
        $tool->apply($change);
    }

    public function testAReviewDeletedMeanwhileMakesTheApprovalFail(): void
    {
        $tool = $this->tool();
        $change = $this->change($tool);
        $this->reviewExists = false;

        try {
            $tool->apply($change);
            self::fail('A reply was stored for a deleted review.');
        } catch (AiStaleChangeException) {
            self::assertSame(0, $this->stored());
        }
    }

    public function testAReviewThatAlreadyHasAReplyIsRefusedAtTheProposal(): void
    {
        $tool = $this->tool();
        $tool->apply($this->change($tool));

        $this->expectException(AiToolFailedException::class);
        $tool->propose(['review_id' => self::REVIEW_ID, 'reply' => 'Again'], ToolTestContext::admin());
    }

    public function testTheToolRefusesWhenTheCommentModuleIsInactive(): void
    {
        $this->expectException(AiToolFailedException::class);
        $this->tool(commentActive: false)->propose(['review_id' => self::REVIEW_ID, 'reply' => 'x'], ToolTestContext::admin());
    }

    public function testAnUnknownReviewIsRefusedAtTheProposal(): void
    {
        $this->reviewExists = false;

        $this->expectException(AiToolFailedException::class);
        $this->tool()->propose(['review_id' => self::REVIEW_ID, 'reply' => 'x'], ToolTestContext::admin());
    }
}
