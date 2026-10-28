<?php

declare(strict_types=1);

namespace CommerceAgents\Tool\Channel;

use CommerceAgents\Agent\Tool\ToolContext;
use CommerceAgents\Channel\ChannelMessage;
use CommerceAgents\Model\AgentRunQuery;
use CommerceAgents\Service\Approval\ToolApprovals;
use CommerceAgents\Tool\Channel\Gateway\ChannelGatewayInterface;
use Thelia\Core\Security\AccessManager;
use Thelia\Domain\Ai\Tool\AiApprovedChange;
use Thelia\Domain\Ai\Tool\AiChangeProposal;
use Thelia\Domain\Ai\Tool\AiToolContext;
use Thelia\Domain\Ai\Tool\AiToolRisk;
use Thelia\Domain\Ai\Tool\AiWriteToolInterface;
use Thelia\Domain\Ai\Tool\AsAiTool;
use Thelia\Domain\Ai\Tool\Exception\AiStaleChangeException;
use Thelia\Domain\Ai\Tool\Exception\AiToolFailedException;

/**
 * The single LLM-facing channel tool (plan MYO-226 §3.6): the model only writes a message, it never picks a channel
 * or a connector. The channels that receive it are the ones enabled on the agent when an administrator approves
 * the message: if they changed since the proposal, the approval fails instead of sending somewhere else.
 */
#[AsAiTool(
    name: 'commerceagents_send_to_channel',
    description: 'Proposes a message for the channel(s) configured for this agent (e.g. e-mail, Mattermost/Slack webhook). '
        .'The destination is fixed by the agent configuration, not chosen here. '
        .'The message leaves only once an administrator approves it. Only available to the scheduled and triggered agents.',
    module: 'CommerceAgents',
    access: AccessManager::UPDATE,
    risks: [AiToolRisk::ExternalCommunication],
    mcp: false,
)]
final readonly class SendToChannelTool implements AiWriteToolInterface
{
    private const TARGET_PREFIX = 'agent:';

    public function __construct(
        private ChannelGatewayInterface $channelGateway,
        private ChannelBroadcaster $broadcaster,
        private ToolApprovals $approvals,
    ) {
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => [
                'message' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 10000, 'description' => 'Message body'],
                'subject' => ['type' => 'string', 'maxLength' => 200, 'description' => 'Optional subject/title'],
            ],
            'required' => ['message'],
        ];
    }

    public function propose(array $arguments, AiToolContext $context): AiChangeProposal
    {
        $runId = ToolApprovals::runIdOf($context->correlationId);
        $agentDefinitionId = null === $runId ? null : AgentRunQuery::create()->findPk($runId)?->getAgentDefinitionId();
        if (null === $agentDefinitionId) {
            throw new AiToolFailedException('commerceagents_send_to_channel is only available to a scheduled or triggered agent.');
        }

        $body = trim((string) $arguments['message']);
        if ('' === $body) {
            throw new AiToolFailedException('message must not be empty.');
        }
        $subject = isset($arguments['subject']) && '' !== trim((string) $arguments['subject']) ? trim((string) $arguments['subject']) : null;

        $connectors = $this->connectorsOf($agentDefinitionId);
        if ([] === $connectors) {
            throw new AiToolFailedException('No channel configured for this agent.');
        }

        return new AiChangeProposal(
            self::TARGET_PREFIX.$agentDefinitionId,
            \sprintf('Message to %s: %s', implode(', ', $connectors), mb_strimwidth($subject ?? $body, 0, 120, '…')),
            ['channels' => $connectors],
            ['channels' => $connectors, 'subject' => $subject, 'body' => $body],
        );
    }

    public function apply(AiApprovedChange $change): void
    {
        $agentDefinitionId = (int) substr($change->target, \strlen(self::TARGET_PREFIX));

        if ($this->connectorsOf($agentDefinitionId) !== ($change->before['channels'] ?? null)) {
            throw new AiStaleChangeException('The channels of the agent changed since the message was proposed.');
        }

        $entry = $this->approvals->entryOf($change->approvalId);
        $context = new ToolContext(isAdmin: true, agentDefinitionId: $agentDefinitionId, channel: ToolContext::CHANNEL_RUN, agentRunId: $entry?->runId);
        $subject = isset($change->after['subject']) ? (string) $change->after['subject'] : null;

        $outcome = $this->broadcaster->broadcast($agentDefinitionId, new ChannelMessage($subject, (string) ($change->after['body'] ?? '')), $context);

        $failures = array_filter(array_map(static fn (array $result): ?string => $result['error'] ?? null, $outcome['results']));
        if (isset($outcome['error']) || [] !== $failures) {
            throw new AiToolFailedException(isset($outcome['error']) ? (string) $outcome['error'] : 'The message could not be sent on every channel: '.implode(' | ', $failures));
        }
    }

    /**
     * @return list<string> the connectors enabled on the agent, sorted
     */
    private function connectorsOf(int $agentDefinitionId): array
    {
        $codes = array_map(static fn (array $channel): string => $channel['connectorCode'], $this->channelGateway->getEnabledChannelsForAgent($agentDefinitionId));
        sort($codes);

        return $codes;
    }
}
