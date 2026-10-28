<?php

declare(strict_types=1);

namespace CommerceAgents\Tool\Channel\Gateway;

interface ChannelGatewayInterface
{
    /**
     * Enabled channels configured for the given agent definition, settings
     * already decrypted. The channel to use is picked by this configuration,
     * never by the LLM (plan MYO-226 §3.6).
     *
     * @return list<array{id: int, connectorCode: string, settings: array}>
     */
    public function getEnabledChannelsForAgent(int $agentDefinitionId): array;
}
