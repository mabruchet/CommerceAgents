<?php

declare(strict_types=1);

namespace CommerceAgents\Tests\Support;

use CommerceAgents\Channel\ChannelConnectorInterface;
use CommerceAgents\Channel\ChannelException;
use CommerceAgents\Channel\ChannelMessage;
use CommerceAgents\Channel\ConnectorTestResult;

/**
 * A connector that records what it is asked to send, or refuses to.
 */
final class RecordingChannelConnector implements ChannelConnectorInterface
{
    /** @var list<array{message: ChannelMessage, settings: array<string, mixed>}> */
    public array $sent = [];

    public ?ChannelException $failWith = null;

    public function __construct(private readonly string $code = 'mail')
    {
    }

    public function getCode(): string
    {
        return $this->code;
    }

    public function getLabel(): string
    {
        return ucfirst($this->code);
    }

    public function getSettingsSchema(): array
    {
        return ['type' => 'object', 'properties' => []];
    }

    public function test(array $settings): ConnectorTestResult
    {
        return ConnectorTestResult::success('ok');
    }

    public function send(ChannelMessage $message, array $settings): void
    {
        if (null !== $this->failWith) {
            throw $this->failWith;
        }

        $this->sent[] = ['message' => $message, 'settings' => $settings];
    }
}
