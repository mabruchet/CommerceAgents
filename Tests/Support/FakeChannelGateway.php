<?php

declare(strict_types=1);

namespace CommerceAgents\Tests\Support;

use CommerceAgents\Tool\Channel\Gateway\ChannelGatewayInterface;

final class FakeChannelGateway implements ChannelGatewayInterface
{
    /** @var list<array{id: int, connectorCode: string, settings: array}> */
    public array $channels;

    public function __construct(array $channels = [])
    {
        $this->channels = $channels;
    }

    public function getEnabledChannelsForAgent(int $agentDefinitionId): array
    {
        return $this->channels;
    }
}
