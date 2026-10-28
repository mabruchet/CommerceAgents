<?php

declare(strict_types=1);

namespace CommerceAgents\Service\Channel;

use CommerceAgents\Model\AgentChannelQuery;
use CommerceAgents\Tool\Channel\Gateway\ChannelGatewayInterface;

final readonly class TheliaChannelGateway implements ChannelGatewayInterface
{
    public function __construct(
        private ChannelConnectorConfigService $channelConfig,
    ) {
    }

    /**
     * Settings come from the centralized, per-connector configuration
     * (MYO-300: "configure once"), not from agent_channel.settings — a row
     * only records which connector an agent uses and whether it's enabled.
     */
    public function getEnabledChannelsForAgent(int $agentDefinitionId): array
    {
        $channels = [];
        foreach (AgentChannelQuery::create()->filterByAgentDefinitionId($agentDefinitionId)->filterByEnabled(1)->find() as $model) {
            $channels[] = [
                'id' => $model->getId(),
                'connectorCode' => $model->getConnectorCode(),
                'settings' => $this->channelConfig->getSettings($model->getConnectorCode()),
            ];
        }

        return $channels;
    }
}
