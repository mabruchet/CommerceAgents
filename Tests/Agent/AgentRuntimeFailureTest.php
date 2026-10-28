<?php

declare(strict_types=1);

namespace CommerceAgents\Tests\Agent;

use CommerceAgents\Agent\AgentEvent;
use CommerceAgents\Agent\AgentRuntime;
use CommerceAgents\Agent\History\LlmMessage;
use CommerceAgents\Agent\Tool\ToolContext;
use CommerceAgents\Agent\Tool\ToolRegistry;
use CommerceAgents\Tests\Support\FakeActorResolver;
use CommerceAgents\Tests\Support\FakeAiGateway;
use CommerceAgents\Tests\Support\FakeAiToolRegistry;
use Thelia\Domain\Ai\AiToolCall;
use Thelia\Domain\Ai\Exception\AiProviderUnavailableException;
use Thelia\Domain\Ai\Service\AiFailureExplainer;
use Thelia\Test\IntegrationTestCase;

/**
 * What the reader of a failure of the AI layer learns: a visitor never gets a detail, an administrator gets the
 * sentence of the core, nobody gets the message of the exception or an internal counter.
 */
final class AgentRuntimeFailureTest extends IntegrationTestCase
{
    private const SECRET = 'HTTP 401 invalid x-api-key sk-live-123456';

    /**
     * @return list<AgentEvent>
     */
    private function play(FakeAiGateway $gateway, ToolContext $context, string $usage, int $maxIterations = 5): array
    {
        $runtime = new AgentRuntime(
            $gateway,
            new FakeAiToolRegistry(),
            new ToolRegistry(),
            new FakeActorResolver(),
            null,
            $this->getService(AiFailureExplainer::class),
        );

        return iterator_to_array($runtime->runTurn([LlmMessage::user('Hello')], 'system', $context, $usage, null, null, $maxIterations), false);
    }

    private function providerDown(): FakeAiGateway
    {
        return (new FakeAiGateway())->answer(new AiProviderUnavailableException('acme-main', false, self::SECRET));
    }

    public function testAVisitorNeverLearnsTheConnectionNorTheProviderMessage(): void
    {
        $events = $this->play($this->providerDown(), new ToolContext(isAdmin: false, locale: 'en_US'), AgentRuntime::SHOPPING_USAGE);

        $message = (string) $events[0]->payload['message'];
        $this->assertSame(AgentEvent::ERROR, $events[0]->type);
        $this->assertStringNotContainsString('acme-main', $message);
        $this->assertStringNotContainsString('sk-live', $message);
        $this->assertStringNotContainsString('401', $message);
    }

    public function testAnAdministratorGetsTheSentenceOfTheCoreNotTheMessageOfTheException(): void
    {
        $events = $this->play($this->providerDown(), new ToolContext(isAdmin: true, adminId: 1, locale: 'en_US'), AgentRuntime::MERCHANT_USAGE);

        $message = (string) $events[0]->payload['message'];
        $this->assertStringContainsString('acme-main', $message);
        $this->assertStringContainsString('refused the call', $message);
        $this->assertStringNotContainsString('sk-live', $message);
        $this->assertSame('provider_unavailable', $events[0]->payload['reason']);
    }

    public function testTheLimitOfToolIterationsIsAGenericErrorNotAnInternalCounter(): void
    {
        $gateway = (new FakeAiGateway())->answer(FakeAiGateway::response('', null, [new AiToolCall('call-1', 'get_cart', [])]));

        $events = $this->play($gateway, new ToolContext(isAdmin: false, locale: 'en_US'), AgentRuntime::SHOPPING_USAGE, 1);

        $last = $events[array_key_last($events)];
        $this->assertSame(AgentEvent::ERROR, $last->type);
        $this->assertStringNotContainsString('iteration', (string) $last->payload['message']);
    }
}
