<?php

declare(strict_types=1);

namespace CommerceAgents\Tests\Tool\Approval;

use CommerceAgents\Agent\AgentRuntime;
use CommerceAgents\Tests\Support\LogsInAdmin;
use Thelia\Domain\Ai\AiActor;
use Thelia\Domain\Ai\AiToolCall;
use Thelia\Domain\Ai\Tool\AiToolApprovalServiceInterface;
use Thelia\Domain\Ai\Tool\AiToolApprovalStatus;
use Thelia\Domain\Ai\Tool\AiToolApprovalView;
use Thelia\Domain\Ai\Tool\AiToolCallStatus;
use Thelia\Domain\Ai\Tool\AiToolContext;
use Thelia\Domain\Ai\Tool\AiToolRegistryInterface;
use Thelia\Domain\Ai\Tool\AiToolResult;
use Thelia\Domain\Ai\Tool\Exception\AiToolApprovalException;
use Thelia\Domain\Ai\Tool\Exception\AiToolApprovalFailure;
use Thelia\Model\Admin;
use Thelia\Model\AiToolApprovalQuery;
use Thelia\Test\IntegrationTestCase;

/**
 * The write tools of the module as an administrator meets them: the model asks through the real registry of the
 * core, the registry stores a proposal, and only the approval service of the core, in the session of an
 * administrator, applies it. Nothing here calls a tool by hand.
 */
abstract class ApprovedToolTestCase extends IntegrationTestCase
{
    use LogsInAdmin;

    /** A conversation of its own per test: the rate limiter of the registry keeps its windows between runs. */
    private string $conversation;

    protected function setUp(): void
    {
        parent::setUp();

        $this->conversation = 'commerceagents.conversation.'.bin2hex(random_bytes(8));
    }

    protected function tearDown(): void
    {
        $this->logOutAdmin();

        parent::tearDown();
    }

    protected function registry(): AiToolRegistryInterface
    {
        return self::getContainer()->get(AiToolRegistryInterface::class);
    }

    protected function approvals(): AiToolApprovalServiceInterface
    {
        return self::getContainer()->get(AiToolApprovalServiceInterface::class);
    }

    /**
     * The model of an administrator asks for a tool, as a run or the merchant chat would.
     *
     * @param array<string, mixed> $arguments
     */
    protected function ask(Admin $admin, string $tool, array $arguments, ?string $correlationId = null, string $usage = AgentRuntime::MERCHANT_USAGE): AiToolResult
    {
        $offer = $this->registry()->offer(new AiToolContext(AiActor::admin($admin->getId()), $usage, $correlationId ?? $this->conversation, 'en_US'), [$tool]);

        return $this->registry()->call(new AiToolCall('toolu_'.uniqid(), $tool, $arguments), $offer->context);
    }

    /**
     * @param array<string, mixed> $arguments
     */
    protected function propose(Admin $admin, string $tool, array $arguments, ?string $correlationId = null): int
    {
        $result = $this->ask($admin, $tool, $arguments, $correlationId);

        self::assertSame(AiToolCallStatus::PendingApproval, $result->status, json_encode($result->content));
        self::assertNotNull($result->approvalId);

        return $result->approvalId;
    }

    protected function approve(Admin $approver, int $approvalId): AiToolApprovalView
    {
        $this->logInAsAdmin($approver);

        return $this->approvals()->approve($approvalId);
    }

    protected function statusOf(int $approvalId): string
    {
        $row = AiToolApprovalQuery::create()->filterById($approvalId)->findOne();
        self::assertNotNull($row);

        return $row->getStatus();
    }

    /**
     * A second decision on a decided proposal is refused: the change is never applied twice.
     */
    protected function assertASecondDecisionIsRefused(Admin $approver, int $approvalId): void
    {
        $this->logInAsAdmin($approver);

        foreach ([fn () => $this->approvals()->approve($approvalId), fn () => $this->approvals()->reject($approvalId)] as $decision) {
            try {
                $decision();
                self::fail('A decided proposal accepted a second decision.');
            } catch (AiToolApprovalException $exception) {
                self::assertSame(AiToolApprovalFailure::NotPending, $exception->reason);
            }
        }
    }

    protected function assertApplied(AiToolApprovalView $view): void
    {
        self::assertSame(AiToolApprovalStatus::Applied, $view->status, (string) $view->error);
    }

    protected function assertFailedWith(AiToolApprovalView $view, string $message): void
    {
        self::assertSame(AiToolApprovalStatus::Failed, $view->status);
        self::assertSame($message, $view->error);
    }
}
