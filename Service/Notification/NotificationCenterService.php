<?php

declare(strict_types=1);

namespace CommerceAgents\Service\Notification;

use CommerceAgents\Model\AgentNotificationAck;
use CommerceAgents\Model\AgentNotificationAckQuery;
use CommerceAgents\Model\AgentOutboundMessage;
use CommerceAgents\Model\AgentOutboundMessageQuery;
use CommerceAgents\Service\Approval\ApprovalVisibility;
use CommerceAgents\Service\Approval\BriefUrgencyClassifier;
use CommerceAgents\Service\Approval\ToolApprovalEntry;
use CommerceAgents\Service\Approval\ToolApprovals;
use Propel\Runtime\ActiveQuery\Criteria;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Aggregates the notification center topbar's three sources (MYO-481/483,
 * data layer MYO-484): pending approvals of the core (proposals of the tools of the module), their "Brief now"
 * subset (via {@see BriefUrgencyClassifier} -- not a 4th table, see the
 * parent issue), and `agent_outbound_message` rows. "Unread" is derived from
 * the absence of a matching `agent_notification_ack` row for the requesting
 * admin: two admins never extinguish each other's badge, and acking a Brief
 * "now" item acks the same approval backing it -- there is no
 * separate ack per visual group.
 */
final readonly class NotificationCenterService
{
    public const TYPE_TOOL_APPROVAL = 'tool_approval';
    public const TYPE_OUTBOUND_MESSAGE = 'outbound_message';

    public function __construct(
        private UrlGeneratorInterface $urlGenerator,
        private ToolApprovals $approvals,
        private ApprovalVisibility $visibility,
    ) {
    }

    /**
     * @return array{
     *     counts: array{total: int, stagedChange: int, outboundMessage: int, brief: int},
     *     items: array{stagedChange: list<array<string, mixed>>, outboundMessage: list<array<string, mixed>>},
     * }
     */
    public function summaryForAdmin(int $adminId): array
    {
        $ackedStagedChangeIds = $this->ackedSourceIds($adminId, self::TYPE_TOOL_APPROVAL);
        $ackedOutboundMessageIds = $this->ackedSourceIds($adminId, self::TYPE_OUTBOUND_MESSAGE);

        $stagedChangeItems = [];
        $briefCount = 0;
        foreach ($this->visibility->visibleTo($adminId, $this->approvals->pending()) as $change) {
            if (\in_array($change->id, $ackedStagedChangeIds, true)) {
                continue;
            }

            $urgency = $this->classifyUrgency($change);
            if ($urgency === BriefUrgencyClassifier::NOW) {
                ++$briefCount;
            }

            $stagedChangeItems[] = $this->stagedChangeItem($change, $urgency);
        }

        $outboundItems = [];
        foreach ($this->outboundMessages() as $message) {
            if (\in_array($message->getId(), $ackedOutboundMessageIds, true)) {
                continue;
            }

            $outboundItems[] = $this->outboundMessageItem($message);
        }

        return [
            'counts' => [
                'total' => \count($stagedChangeItems) + \count($outboundItems),
                'stagedChange' => \count($stagedChangeItems),
                'outboundMessage' => \count($outboundItems),
                'brief' => $briefCount,
            ],
            'items' => [
                'stagedChange' => $stagedChangeItems,
                'outboundMessage' => $outboundItems,
            ],
        ];
    }

    /**
     * Idempotent upsert (MYO-484 AC1): replaying the same ack never
     * duplicates a row nor errors, it is a no-op past the first call.
     */
    public function ack(int $adminId, string $sourceType, int $sourceId): void
    {
        $existing = AgentNotificationAckQuery::create()
            ->filterByAdminId($adminId)
            ->filterBySourceType($sourceType)
            ->filterBySourceId($sourceId)
            ->findOne();

        if ($existing !== null) {
            return;
        }

        (new AgentNotificationAck())
            ->setAdminId($adminId)
            ->setSourceType($sourceType)
            ->setSourceId($sourceId)
            ->setAckedAt(new \DateTime())
            ->save();
    }

    /**
     * @return list<int>
     */
    private function ackedSourceIds(int $adminId, string $sourceType): array
    {
        return AgentNotificationAckQuery::create()
            ->filterByAdminId($adminId)
            ->filterBySourceType($sourceType)
            ->select('SourceId')
            ->find()
            ->getData();
    }

    /**
     * @return AgentOutboundMessage[]
     */
    private function outboundMessages(): array
    {
        return AgentOutboundMessageQuery::create()
            ->orderById(Criteria::DESC)
            ->find()
            ->getData();
    }

    private function classifyUrgency(ToolApprovalEntry $change): string
    {
        $rating = is_numeric($change->before['rating'] ?? null) ? (int) $change->before['rating'] : null;

        return BriefUrgencyClassifier::classify($change->toolName, $rating);
    }

    /**
     * @return array<string, mixed>
     */
    private function stagedChangeItem(ToolApprovalEntry $change, string $urgency): array
    {
        return [
            'sourceType' => self::TYPE_TOOL_APPROVAL,
            'sourceId' => $change->id,
            'targetType' => $change->toolName,
            'targetId' => $change->target,
            'label' => $change->summary,
            'urgency' => $urgency,
            'createdAt' => $change->createdAt?->format(\DATE_ATOM),
            'url' => $this->urlGenerator->generate('commerceagents_changes'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function outboundMessageItem(AgentOutboundMessage $message): array
    {
        return [
            'sourceType' => self::TYPE_OUTBOUND_MESSAGE,
            'sourceId' => $message->getId(),
            'channel' => $message->getChannel(),
            'label' => $this->outboundMessageLabel($message),
            'createdAt' => ($message->getSentAt() ?? $message->getCreatedAt())?->format(\DATE_ATOM),
            'url' => $this->urlGenerator->generate('commerceagents_agents_runs_show', ['id' => $message->getAgentRunId()]),
        ];
    }

    /**
     * Not run through the translator: `channel` is a connector code
     * (`mail`/`slack`/`mattermost`, see ChannelConnectorInterface), not a
     * phrase -- there is nothing here to localize.
     */
    private function outboundMessageLabel(AgentOutboundMessage $message): string
    {
        $target = $message->getRecipient() ?: $message->getBusinessReference();

        return $target !== null && $target !== ''
            ? \sprintf('%s → %s', $message->getChannel(), $target)
            : $message->getChannel();
    }
}
