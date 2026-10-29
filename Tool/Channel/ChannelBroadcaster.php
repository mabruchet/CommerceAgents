<?php

declare(strict_types=1);

namespace CommerceAgents\Tool\Channel;

use CommerceAgents\Agent\Tool\AgentOutboundMessageLoggerInterface;
use CommerceAgents\Agent\Tool\ToolContext;
use CommerceAgents\Channel\ChannelConnectorRegistry;
use CommerceAgents\Channel\ChannelException;
use CommerceAgents\Channel\ChannelMessage;
use CommerceAgents\Tool\Channel\Gateway\ChannelGatewayInterface;

/**
 * Fan-out-and-log send path: resolves the agent's enabled channels, sends
 * through each connector, and logs one agent_outbound_message row per channel
 * result. It sends at once: what the model proposed was approved before it
 * gets here (SendToChannelTool::apply()), and a "resend this report" action is
 * a decision of the administrator who clicks it. Both go through the same
 * delivery and audit path.
 */
final readonly class ChannelBroadcaster
{
    public function __construct(
        private ChannelGatewayInterface $channelGateway,
        private ChannelConnectorRegistry $registry,
        private ?AgentOutboundMessageLoggerInterface $outboundMessageLogger = null,
    ) {
    }

    /**
     * @return array{results: list<array{channelId: int, status?: string, error?: string}>, error?: string}
     */
    public function broadcast(int $agentDefinitionId, ChannelMessage $message, ToolContext $ctx): array
    {
        $channels = $this->channelGateway->getEnabledChannelsForAgent($agentDefinitionId);
        if ($channels === []) {
            return ['results' => [], 'error' => 'No channel configured for this agent'];
        }

        $results = [];
        foreach ($channels as $channel) {
            $connector = $this->registry->get($channel['connectorCode']);
            if ($connector === null) {
                $result = ['channelId' => $channel['id'], 'error' => \sprintf('Unknown connector "%s"', $channel['connectorCode'])];
                $results[] = $result;
                $this->logOutbound($ctx, $channel, $result);
                continue;
            }

            try {
                $connector->send($message, $channel['settings']);
                $result = ['channelId' => $channel['id'], 'status' => 'sent'];
            } catch (ChannelException $exception) {
                $result = ['channelId' => $channel['id'], 'error' => $exception->getMessage()];
            }
            $results[] = $result;
            $this->logOutbound($ctx, $channel, $result);
        }

        return ['results' => $results];
    }

    /**
     * @param array{id: int, connectorCode: string, settings: array<string, mixed>} $channel
     * @param array{channelId: int, status?: string, error?: string}                $result
     */
    private function logOutbound(ToolContext $ctx, array $channel, array $result): void
    {
        if ($this->outboundMessageLogger === null) {
            return;
        }

        $status = match (true) {
            isset($result['error']) => AgentOutboundMessageLoggerInterface::STATUS_FAILED,
            default => AgentOutboundMessageLoggerInterface::STATUS_SENT,
        };

        $recipient = $channel['settings']['to'] ?? $channel['settings']['url'] ?? null;

        $this->outboundMessageLogger->log(
            $ctx,
            $channel['connectorCode'],
            \is_string($recipient) ? $recipient : null,
            $status,
            $result['error'] ?? null,
        );
    }
}
