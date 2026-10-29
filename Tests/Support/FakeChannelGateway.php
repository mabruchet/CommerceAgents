<?php

declare(strict_types=1);

namespace CommerceAgents\Tests\Support;

use CommerceAgents\Tool\Channel\Gateway\ChannelGatewayInterface;

final class FakeChannelGateway implements ChannelGatewayInterface
{
    /** @var list<array{id: int, connectorCode: string, settings: array<string, mixed>}> */
    public array $channels;

    /**
     * @param list<array{id: int, connectorCode: string, settings: array<string, mixed>}> $channels
     */
    public function __construct(array $channels = [])
    {
        $this->channels = $channels;
    }

    /**
     * @return list<array{id: int, connectorCode: string, settings: array<string, mixed>}>
     */
    public function getEnabledChannelsForAgent(int $agentDefinitionId): array
    {
        return $this->channels;
    }
}
