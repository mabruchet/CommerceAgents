<?php

declare(strict_types=1);

namespace CommerceAgents\Tests\Tool\Approval;

use CommerceAgents\Channel\ChannelConnectorRegistry;
use CommerceAgents\Channel\ChannelException;
use CommerceAgents\Model\AgentDefinition;
use CommerceAgents\Model\AgentRun;
use CommerceAgents\Service\Approval\ToolApprovals;
use CommerceAgents\Service\Run\AgentRunQueue;
use CommerceAgents\Tests\Support\RecordingChannelConnector;
use CommerceAgents\Tests\Support\RecordingOutboundMessageLogger;
use CommerceAgents\Tests\Support\ToolTestContext;
use CommerceAgents\Tool\Channel\ChannelBroadcaster;
use CommerceAgents\Tool\Channel\Gateway\ChannelGatewayInterface;
use CommerceAgents\Tool\Channel\SendToChannelTool;
use Thelia\Domain\Ai\AiActor;
use Thelia\Domain\Ai\AiActorType;
use Thelia\Domain\Ai\Tool\AiApprovedChange;
use Thelia\Domain\Ai\Tool\AiToolCallStatus;
use Thelia\Domain\Ai\Tool\AiToolContext;
use Thelia\Domain\Ai\Tool\Exception\AiStaleChangeException;
use Thelia\Domain\Ai\Tool\Exception\AiToolFailedException;

/**
 * A message for the channels of an agent: proposed from inside a run, sent only on approval, and only if the
 * agent still has the channels it had when the message was proposed.
 */
final class ChannelMessageApprovalTest extends ApprovedToolTestCase
{
    /** @var list<array{id: int, connectorCode: string, settings: array<string, mixed>}> */
    private array $channels;

    private RecordingChannelConnector $webhook;

    private RecordingOutboundMessageLogger $trail;

    private int $agentId;

    private AiToolContext $runContext;

    protected function setUp(): void
    {
        parent::setUp();

        $this->webhook = new RecordingChannelConnector('webhook');
        $this->trail = new RecordingOutboundMessageLogger();
        $this->channels = [['id' => 1, 'connectorCode' => 'webhook', 'settings' => ['url' => 'https://hooks.example.test/x']]];

        $definition = (new AgentDefinition())->setCode('channel-test-'.uniqid())->setTitle('Channel test')->setEnabled(1);
        $definition->save($this->getPropelConnection());
        $this->agentId = $definition->getId();
        $run = (new AgentRun())->setAgentDefinitionId($this->agentId)->setStatus(AgentRunQueue::STATUS_QUEUED)->setContext('{"trigger":"cron"}');
        $run->save($this->getPropelConnection());
        $this->runContext = new AiToolContext(AiActor::admin(1), 'commerceagents.run', ToolApprovals::runCorrelation($run->getId()), 'en_US');
    }

    private function tool(): SendToChannelTool
    {
        $channels = &$this->channels;
        $gateway = new class($channels) implements ChannelGatewayInterface {
            /**
             * @param list<array{id: int, connectorCode: string, settings: array<string, mixed>}> $channels
             */
            public function __construct(private array &$channels)
            {
            }

            public function getEnabledChannelsForAgent(int $agentDefinitionId): array
            {
                return $this->channels;
            }
        };

        return new SendToChannelTool($gateway, new ChannelBroadcaster($gateway, new ChannelConnectorRegistry([$this->webhook]), $this->trail), $this->getService(ToolApprovals::class));
    }

    private function change(SendToChannelTool $tool): AiApprovedChange
    {
        $proposal = $tool->propose(['message' => 'Weekly report', 'subject' => 'Report'], $this->runContext);

        return new AiApprovedChange(4243, 'commerceagents_send_to_channel', $proposal->target, [], $proposal->before, $proposal->after, 1, AiActorType::Admin);
    }

    public function testTheProposalSendsNothingAndTheApprovalSendsTheMessageToTheChannels(): void
    {
        $tool = $this->tool();
        $change = $this->change($tool);

        self::assertSame(['webhook'], $change->before['channels']);
        self::assertSame([], $this->webhook->sent);

        $tool->apply($change);

        self::assertCount(1, $this->webhook->sent);
        self::assertSame('Report', $this->sentByWebhook()[0]['message']->subject);
        self::assertSame('sent', $this->trail->logged[0]['status']);
    }

    public function testChannelsChangedMeanwhileMakeTheApprovalFailAndNothingIsSent(): void
    {
        $tool = $this->tool();
        $change = $this->change($tool);
        $this->channels[] = ['id' => 2, 'connectorCode' => 'mail', 'settings' => ['to' => 'boss@example.com']];

        try {
            $tool->apply($change);
            self::fail('A message left to channels the proposal did not name.');
        } catch (AiStaleChangeException) {
            self::assertSame([], $this->webhook->sent);
        }
    }

    public function testAFailingConnectorFailsTheApprovalWithItsMessage(): void
    {
        $tool = $this->tool();
        $change = $this->change($tool);
        $this->webhook->failWith = new ChannelException('Webhook answered 500');

        $this->expectException(AiToolFailedException::class);
        $this->expectExceptionMessage('Webhook answered 500');
        $tool->apply($change);
    }

    public function testAnAgentWithoutChannelRefusesTheProposal(): void
    {
        $this->channels = [];

        $this->expectException(AiToolFailedException::class);
        $this->tool()->propose(['message' => 'x'], $this->runContext);
    }

    public function testTheToolIsRefusedOutsideAnAgentRun(): void
    {
        $this->expectException(AiToolFailedException::class);
        $this->tool()->propose(['message' => 'x'], ToolTestContext::admin());
    }

    public function testTheMerchantChatGetsAFailedResultNotAProposal(): void
    {
        $result = $this->ask($this->createFixtureFactory()->admin(), 'commerceagents_send_to_channel', ['message' => 'x']);

        self::assertNotSame(AiToolCallStatus::PendingApproval, $result->status);
        self::assertNull($result->approvalId);
    }

    /**
     * @return list<array{message: \CommerceAgents\Channel\ChannelMessage, settings: array<string, mixed>}>
     */
    private function sentByWebhook(): array
    {
        return $this->webhook->sent;
    }
}
