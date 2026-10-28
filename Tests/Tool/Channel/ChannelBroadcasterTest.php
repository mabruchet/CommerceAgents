<?php

declare(strict_types=1);

namespace CommerceAgents\Tests\Tool\Channel;

use CommerceAgents\Agent\Tool\ToolContext;
use CommerceAgents\Channel\ChannelConnectorRegistry;
use CommerceAgents\Channel\ChannelException;
use CommerceAgents\Channel\ChannelMessage;
use CommerceAgents\Tests\Support\FakeChannelGateway;
use CommerceAgents\Tests\Support\FakeDirectConnector;
use CommerceAgents\Tests\Support\FakeOutboundMessageLogger;
use CommerceAgents\Tool\Channel\ChannelBroadcaster;
use PHPUnit\Framework\TestCase;

/**
 * MYO-335: ChannelBroadcaster is the fan-out-and-log logic extracted out of
 * SendToChannelTool so a BO-triggered resend goes through the exact same
 * delivery/audit path. It always sends: the approval happened before.
 */
final class ChannelBroadcasterTest extends TestCase
{
    private function context(): ToolContext
    {
        return new ToolContext(isAdmin: true, agentDefinitionId: 7, channel: ToolContext::CHANNEL_RUN, agentRunId: 99);
    }

    public function testReturnsAnErrorWhenNoChannelIsConfigured(): void
    {
        $broadcaster = new ChannelBroadcaster(new FakeChannelGateway([]), new ChannelConnectorRegistry());

        $outcome = $broadcaster->broadcast(7, new ChannelMessage(null, 'hello'), $this->context());

        $this->assertSame('No channel configured for this agent', $outcome['error']);
        $this->assertSame([], $outcome['results']);
    }

    public function testSendsDirectlyThroughTheConnectorAndLogsIt(): void
    {
        $connector = new FakeDirectConnector();
        $registry = new ChannelConnectorRegistry();
        $registry->register($connector);
        $gateway = new FakeChannelGateway([
            ['id' => 1, 'connectorCode' => 'webhook', 'settings' => ['url' => 'https://hooks.example/x']],
        ]);
        $outboundLogger = new FakeOutboundMessageLogger();
        $broadcaster = new ChannelBroadcaster($gateway, $registry, $outboundLogger);

        $outcome = $broadcaster->broadcast(7, new ChannelMessage('Rapport', 'Corps du rapport'), $this->context());

        $this->assertSame('sent', $outcome['results'][0]['status']);
        $this->assertSame('Corps du rapport', $connector->sent[0]->body);
        $this->assertSame('sent', $outboundLogger->logged[0]['status']);
    }

    public function testReportsAConnectorFailurePerChannelWithoutThrowing(): void
    {
        $connector = new FakeDirectConnector();
        $connector->throwOnSend = new ChannelException('Timeout');
        $registry = new ChannelConnectorRegistry();
        $registry->register($connector);
        $gateway = new FakeChannelGateway([
            ['id' => 1, 'connectorCode' => 'webhook', 'settings' => []],
        ]);
        $outboundLogger = new FakeOutboundMessageLogger();
        $broadcaster = new ChannelBroadcaster($gateway, $registry, $outboundLogger);

        $outcome = $broadcaster->broadcast(7, new ChannelMessage(null, 'hello'), $this->context());

        $this->assertSame('Timeout', $outcome['results'][0]['error']);
        $this->assertSame('failed', $outboundLogger->logged[0]['status']);
    }

    public function testReportsAnUnknownConnectorPerChannelAndLogsItAsFailed(): void
    {
        $gateway = new FakeChannelGateway([['id' => 1, 'connectorCode' => 'telegram', 'settings' => []]]);
        $outboundLogger = new FakeOutboundMessageLogger();
        $broadcaster = new ChannelBroadcaster($gateway, new ChannelConnectorRegistry(), $outboundLogger);

        $outcome = $broadcaster->broadcast(7, new ChannelMessage(null, 'hello'), $this->context());

        $this->assertArrayHasKey('error', $outcome['results'][0]);
        $this->assertSame('failed', $outboundLogger->logged[0]['status']);
    }

    public function testSendsToEachConfiguredChannelIndependently(): void
    {
        $connector = new FakeDirectConnector();
        $registry = new ChannelConnectorRegistry();
        $registry->register($connector);
        $gateway = new FakeChannelGateway([
            ['id' => 1, 'connectorCode' => 'webhook', 'settings' => ['url' => 'https://hooks.example/a']],
            ['id' => 2, 'connectorCode' => 'telegram', 'settings' => []],
            ['id' => 3, 'connectorCode' => 'webhook', 'settings' => ['url' => 'https://hooks.example/b']],
        ]);

        $outcome = (new ChannelBroadcaster($gateway, $registry))->broadcast(7, new ChannelMessage(null, 'hello'), $this->context());

        $this->assertCount(3, $outcome['results']);
        $this->assertCount(2, $connector->sent);
        $this->assertArrayHasKey('error', $outcome['results'][1]);
    }

    public function testLogsTheRecipientOfAWebhookSend(): void
    {
        $registry = new ChannelConnectorRegistry();
        $registry->register(new FakeDirectConnector());
        $gateway = new FakeChannelGateway([['id' => 1, 'connectorCode' => 'webhook', 'settings' => ['url' => 'https://hooks.example/x']]]);
        $outboundLogger = new FakeOutboundMessageLogger();

        (new ChannelBroadcaster($gateway, $registry, $outboundLogger))->broadcast(7, new ChannelMessage(null, 'Stock bas'), $this->context());

        $this->assertSame('https://hooks.example/x', $outboundLogger->logged[0]['recipient']);
    }
}
