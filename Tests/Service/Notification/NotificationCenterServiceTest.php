<?php

declare(strict_types=1);

namespace CommerceAgents\Tests\Service\Notification;

use CommerceAgents\Model\AgentDefinition;
use CommerceAgents\Model\AgentNotificationAckQuery;
use CommerceAgents\Model\AgentOutboundMessage;
use CommerceAgents\Model\AgentRun;
use CommerceAgents\Service\Notification\NotificationCenterService;
use CommerceAgents\Service\Run\AgentRunQueue;
use CommerceAgents\Tests\Support\ApprovalRows;
use Thelia\Model\AiToolApproval;
use Thelia\Test\IntegrationTestCase;

/**
 * aggregation across the notification center's three groups
 * (tool_approval / outbound_message / brief), and the ack/isolation contract
 * `agent_notification_ack` exists to satisfy.
 */
final class NotificationCenterServiceTest extends IntegrationTestCase
{
    private NotificationCenterService $service;
    private int $firstAdminId;
    private int $secondAdminId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = $this->getService(NotificationCenterService::class);
        // Two superadministrators: a proposal is listed only to an administrator who holds the right of its tool.
        $factory = $this->createFixtureFactory();
        $this->firstAdminId = $factory->admin()->getId();
        $this->secondAdminId = $factory->admin()->getId();
    }

    /**
     * @param array<string, mixed> $payloadBefore
     */
    private function stagedChange(string $toolName, array $payloadBefore = []): AiToolApproval
    {
        return ApprovalRows::create($toolName, 'target:'.random_int(1, 999999), $payloadBefore);
    }

    private function outboundMessage(): AgentOutboundMessage
    {
        $definition = (new AgentDefinition())
            ->setCode('test-'.uniqid('', true))
            ->setTitle('Test agent');
        $definition->save();

        $run = (new AgentRun())
            ->setAgentDefinitionId($definition->getId())
            ->setStatus(AgentRunQueue::STATUS_RUNNING);
        $run->save();

        $message = (new AgentOutboundMessage())
            ->setAgentRunId($run->getId())
            ->setAgentDefinitionId($definition->getId())
            ->setChannel('mail')
            ->setRecipient('client@example.com')
            ->setStatus('sent')
            ->setSentAt(new \DateTime());
        $message->save();

        return $message;
    }

    public function testCountsAreZeroWithNoData(): void
    {
        $summary = $this->service->summaryForAdmin($this->firstAdminId);

        $this->assertSame(['total' => 0, 'stagedChange' => 0, 'outboundMessage' => 0, 'brief' => 0], $summary['counts']);
        $this->assertSame([], $summary['items']['stagedChange']);
        $this->assertSame([], $summary['items']['outboundMessage']);
    }

    public function testCountsReflectAMixOfTheThreeGroups(): void
    {
        // commerceagents_update_stock is always "now" (BriefUrgencyClassifier).
        $this->stagedChange('commerceagents_update_stock');
        // commerceagents_update_price is always "watch".
        $this->stagedChange('commerceagents_update_price');
        $this->outboundMessage();

        $summary = $this->service->summaryForAdmin($this->firstAdminId);

        $this->assertSame(2, $summary['counts']['stagedChange']);
        $this->assertSame(1, $summary['counts']['outboundMessage']);
        $this->assertSame(1, $summary['counts']['brief']);
        $this->assertSame(3, $summary['counts']['total']);
        $this->assertCount(2, $summary['items']['stagedChange']);
        $this->assertCount(1, $summary['items']['outboundMessage']);
    }

    public function testAReviewReplyWithALowRatingCountsAsBrief(): void
    {
        $this->stagedChange('commerceagents_draft_review_reply', ['rating' => 1]);

        $summary = $this->service->summaryForAdmin($this->firstAdminId);

        $this->assertSame(1, $summary['counts']['brief']);
        $this->assertSame('now', $summary['items']['stagedChange'][0]['urgency']);
    }

    public function testAnAckedItemDisappearsFromTheCount(): void
    {
        $change = $this->stagedChange('commerceagents_update_stock');

        $this->service->ack($this->firstAdminId, NotificationCenterService::TYPE_TOOL_APPROVAL, $change->getId());
        $summary = $this->service->summaryForAdmin($this->firstAdminId);

        $this->assertSame(0, $summary['counts']['stagedChange']);
        $this->assertSame(0, $summary['counts']['brief']);
        $this->assertSame([], $summary['items']['stagedChange']);
    }

    public function testAckingAnOutboundMessageDoesNotAffectStagedChangeCounts(): void
    {
        $this->stagedChange('commerceagents_update_stock');
        $message = $this->outboundMessage();

        $this->service->ack($this->firstAdminId, NotificationCenterService::TYPE_OUTBOUND_MESSAGE, $message->getId());
        $summary = $this->service->summaryForAdmin($this->firstAdminId);

        $this->assertSame(1, $summary['counts']['stagedChange']);
        $this->assertSame(0, $summary['counts']['outboundMessage']);
    }

    public function testAckIsIdempotent(): void
    {
        $change = $this->stagedChange('commerceagents_update_stock');

        $this->service->ack($this->firstAdminId, NotificationCenterService::TYPE_TOOL_APPROVAL, $change->getId());
        $this->service->ack($this->firstAdminId, NotificationCenterService::TYPE_TOOL_APPROVAL, $change->getId());

        $this->assertSame(
            1,
            AgentNotificationAckQuery::create()
                ->filterByAdminId($this->firstAdminId)
                ->filterBySourceType(NotificationCenterService::TYPE_TOOL_APPROVAL)
                ->filterBySourceId($change->getId())
                ->count(),
        );

        $summary = $this->service->summaryForAdmin($this->firstAdminId);
        $this->assertSame(0, $summary['counts']['stagedChange']);
    }

    public function testAckByOneAdminDoesNotExtinguishAnotherAdminsBadge(): void
    {
        $change = $this->stagedChange('commerceagents_update_stock');

        $this->service->ack($this->firstAdminId, NotificationCenterService::TYPE_TOOL_APPROVAL, $change->getId());

        $summaryForOtherAdmin = $this->service->summaryForAdmin($this->secondAdminId);

        $this->assertSame(1, $summaryForOtherAdmin['counts']['stagedChange']);
    }
}
