<?php

declare(strict_types=1);

namespace CommerceAgents\Tests\Support;

use CommerceAgents\Channel\ChannelConnectorInterface;
use CommerceAgents\Channel\ChannelException;
use CommerceAgents\Channel\ChannelMessage;
use CommerceAgents\Channel\ConnectorTestResult;

final class FakeDirectConnector implements ChannelConnectorInterface
{
    /** @var list<ChannelMessage> */
    public array $sent = [];

    public ?ChannelException $throwOnSend = null;

    public function getCode(): string
    {
        return 'webhook';
    }

    public function getLabel(): string
    {
        return 'Webhook';
    }

    /**
     * @return array<string, mixed>
     */
    public function getSettingsSchema(): array
    {
        return ['type' => 'object', 'properties' => []];
    }

    /**
     * @param array<string, mixed> $settings
     */
    public function test(array $settings): ConnectorTestResult
    {
        return ConnectorTestResult::success('ok');
    }

    /**
     * @param array<string, mixed> $settings
     */
    public function send(ChannelMessage $message, array $settings): void
    {
        if ($this->throwOnSend !== null) {
            throw $this->throwOnSend;
        }
        $this->sent[] = $message;
    }
}
