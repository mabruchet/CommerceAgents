<?php

declare(strict_types=1);

namespace CommerceAgents\Tool\Admin;

use CommerceAgents\Model\AgentReviewReply;
use CommerceAgents\Model\AgentReviewReplyQuery;
use CommerceAgents\Service\Approval\ToolApprovals;
use CommerceAgents\Service\ModuleAvailabilityInterface;
use CommerceAgents\Tool\Admin\Gateway\ReviewsGatewayInterface;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Domain\Ai\Tool\AiApprovedChange;
use Thelia\Domain\Ai\Tool\AiChangeProposal;
use Thelia\Domain\Ai\Tool\AiToolContext;
use Thelia\Domain\Ai\Tool\AiWriteToolInterface;
use Thelia\Domain\Ai\Tool\AsAiTool;
use Thelia\Domain\Ai\Tool\Exception\AiStaleChangeException;
use Thelia\Domain\Ai\Tool\Exception\AiToolFailedException;

/**
 * Drafts a reply to a product review: always a proposal, never published directly. The administrator reads the
 * draft and approves or rejects it; the approval stores the reply in the table of this module (the Comment module
 * has no native reply), nothing on the review itself changes.
 */
#[AsAiTool(
    name: 'commerceagents_draft_review_reply',
    description: 'Proposes a reply to a product review, in the shop\'s tone. '
        .'Nothing is published until an administrator approves it.',
    resource: AdminResources::PRODUCT,
    access: AccessManager::UPDATE,
)]
final readonly class DraftReviewReplyTool implements AiWriteToolInterface
{
    private const TARGET_PREFIX = 'review:';

    public const TOOL_NAME = 'commerceagents_draft_review_reply';

    public function __construct(
        private ReviewsGatewayInterface $reviewsGateway,
        private ModuleAvailabilityInterface $moduleAvailability,
        private ToolApprovals $approvals,
    ) {
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => [
                'review_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Review id, e.g. from commerceagents_get_product_reviews'],
                'reply' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 5000, 'description' => 'The drafted reply text'],
            ],
            'required' => ['review_id', 'reply'],
        ];
    }

    public function propose(array $arguments, AiToolContext $context): AiChangeProposal
    {
        if (!$this->moduleAvailability->isActive('Comment')) {
            throw new AiToolFailedException('The "Comment" module is not active on this shop; product reviews are unavailable.');
        }

        $reviewId = (int) $arguments['review_id'];
        $reply = trim((string) $arguments['reply']);
        if ('' === $reply) {
            throw new AiToolFailedException('reply must not be empty.');
        }

        $review = $this->reviewsGateway->findReview($reviewId) ?? throw new AiToolFailedException('Review not found.');

        if (AgentReviewReplyQuery::create()->filterByCommentId($reviewId)->exists()) {
            throw new AiToolFailedException(\sprintf('Review %d already has an approved reply.', $reviewId));
        }

        $target = self::TARGET_PREFIX.$reviewId;
        if ($this->approvals->hasPending(self::TOOL_NAME, $target)) {
            throw new AiToolFailedException(\sprintf('Review %d already has a reply proposal waiting for approval.', $reviewId));
        }

        return new AiChangeProposal(
            $target,
            \sprintf('Reply to the review %d of %s', $reviewId, $review['productRef'] ?? 'a product'),
            ['content' => $review['content'] ?? null, 'rating' => $review['rating'] ?? null],
            ['reply' => $reply],
        );
    }

    public function apply(AiApprovedChange $change): void
    {
        $reviewId = (int) substr($change->target, \strlen(self::TARGET_PREFIX));

        if (null === $this->reviewsGateway->findReview($reviewId)) {
            throw new AiStaleChangeException('The review no longer exists.');
        }

        // The unique index on the comment is the last guard: two approvals of two proposals cannot both store a reply.
        if (AgentReviewReplyQuery::create()->filterByCommentId($reviewId)->exists()) {
            throw new AiStaleChangeException('The review already has an approved reply.');
        }

        $reply = $change->after['reply'] ?? null;
        if (!\is_string($reply) || '' === trim($reply)) {
            throw new AiToolFailedException('The change has no reply text to store.');
        }

        (new AgentReviewReply())
            ->setCommentId($reviewId)
            ->setApprovalId($change->approvalId)
            ->setAgentDefinitionId($this->approvals->entryOf($change->approvalId)?->agentDefinitionId)
            ->setAdminId($change->approverAdminId)
            ->setContent($reply)
            ->save();
    }
}
