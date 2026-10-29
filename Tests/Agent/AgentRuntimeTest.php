<?php

declare(strict_types=1);

namespace CommerceAgents\Tests\Agent;

use CommerceAgents\Agent\AgentRuntime;
use CommerceAgents\Agent\History\LlmMessage;
use CommerceAgents\Agent\Tool\Capability;
use CommerceAgents\Agent\Tool\ToolContext;
use CommerceAgents\Agent\Tool\ToolException;
use CommerceAgents\Agent\Tool\ToolInterface;
use CommerceAgents\Agent\Tool\ToolRegistry;
use CommerceAgents\Tests\Support\FakeActorResolver;
use CommerceAgents\Tests\Support\FakeAiGateway;
use CommerceAgents\Tests\Support\FakeAiToolRegistry;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Thelia\Domain\Ai\AiActor;
use Thelia\Domain\Ai\AiAudience;
use Thelia\Domain\Ai\AiFinishReason;
use Thelia\Domain\Ai\AiMessageRole;
use Thelia\Domain\Ai\AiTokenUsage;
use Thelia\Domain\Ai\AiToolCall;
use Thelia\Domain\Ai\AiToolDefinition;
use Thelia\Domain\Ai\Exception\AiBudgetExceededException;
use Thelia\Domain\Ai\Exception\AiGuardrailBlockedException;
use Thelia\Domain\Ai\Exception\AiProviderUnavailableException;
use Thelia\Domain\Ai\Exception\AiRateLimitExceededException;
use Thelia\Domain\Ai\Exception\AiUsageViolationException;
use Thelia\Domain\Ai\Exception\InactiveAiUsageException;
use Thelia\Domain\Ai\Stream\TextDelta;

final class RecordingLogger extends AbstractLogger
{
    /** @var array<int, array{level: mixed, message: string, context: array<string, mixed>}> */
    public array $records = [];

    public function log($level, string|\Stringable $message, array $context = []): void
    {
        $this->records[] = ['level' => $level, 'message' => (string) $message, 'context' => $context];
    }
}

class RecordingEchoTool implements ToolInterface
{
    public function getRequiredCapability(): string
    {
        return Capability::CATALOG_READ;
    }

    public int $executions = 0;

    public function __construct(private readonly bool $failing = false, private readonly ?\Throwable $failingWith = null)
    {
    }

    public function getName(): string
    {
        return 'echo';
    }

    public function getDescription(): string
    {
        return 'Echoes input';
    }

    /**
     * @return array<string, mixed>
     */
    public function getInputSchema(): array
    {
        return ['type' => 'object', 'properties' => ['text' => ['type' => 'string']], 'required' => []];
    }

    public function isAllowed(ToolContext $ctx): bool
    {
        return true;
    }

    /**
     * @param array<string, mixed> $args
     *
     * @return array<string, mixed>
     */
    public function execute(array $args, ToolContext $ctx): array
    {
        ++$this->executions;
        if ($this->failingWith !== null) {
            throw $this->failingWith;
        }
        if ($this->failing) {
            throw new ToolException('boom');
        }

        return ['echo' => $args['text'] ?? ''];
    }
}

class AgentRuntimeTest extends TestCase
{
    private FakeAiGateway $gateway;

    private FakeAiToolRegistry $aiTools;

    private FakeActorResolver $actors;

    protected function setUp(): void
    {
        $this->gateway = new FakeAiGateway();
        $this->aiTools = new FakeAiToolRegistry();
        $this->actors = new FakeActorResolver();
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function toolCall(string $id = 'tc_1', array $arguments = ['text' => 'hi']): AiToolCall
    {
        return new AiToolCall($id, 'echo', $arguments);
    }

    /**
     * @return list<\CommerceAgents\Agent\AgentEvent>
     */
    private function runTurn(ToolRegistry $registry, ?RecordingLogger $logger = null, int $maxIterations = AgentRuntime::DEFAULT_MAX_ITERATIONS, ?AiActor $actor = null, ?ToolContext $context = null, string $usageId = AgentRuntime::SHOPPING_USAGE): array
    {
        $runtime = new AgentRuntime($this->gateway, $this->aiTools, $registry, $this->actors, $logger);

        return iterator_to_array(
            $runtime->runTurn([LlmMessage::user('Salut')], 'system prompt', $context ?? new ToolContext(), $usageId, 'commerceagents.conversation.7', $actor, $maxIterations),
            false,
        );
    }

    private function registryWith(ToolInterface $tool): ToolRegistry
    {
        $registry = new ToolRegistry();
        $registry->register($tool);

        return $registry;
    }

    public function testSimpleTextTurn(): void
    {
        $this->gateway->streamed(['Bon', 'jour'], FakeAiGateway::response('Bonjour'));

        $events = $this->runTurn(new ToolRegistry());

        $this->assertSame(['text_delta', 'text_delta', 'usage', 'done'], array_column($events, 'type'));
        $this->assertSame('Bon', $events[0]->payload['text']);
        $this->assertSame('jour', $events[1]->payload['text']);
        $this->assertCount(1, $this->gateway->requests);
    }

    public function testTheRequestCarriesTheDeclaredUsageTheSystemPromptAndTheCorrelation(): void
    {
        $this->gateway->streamed(['ok'], FakeAiGateway::response('ok'));

        $this->runTurn($this->registryWith(new RecordingEchoTool()));

        $request = $this->gateway->requests[0];
        $this->assertSame('commerceagents.shopping_assistant', $request->usageId);
        $this->assertSame('system prompt', $request->system);
        $this->assertSame('commerceagents.conversation.7', $request->correlationId);
        $this->assertSame(AiAudience::Public, $this->actors->askedFor);
        $this->assertSame($this->actors->resolve(), $request->actor, 'the actor of the request is the one the registry offered the tools for');
        $this->assertSame(['echo'], array_map(static fn ($tool): string => $tool->name, $request->tools));
        $this->assertSame(AiMessageRole::User, $request->messages[0]->role);
    }

    public function testToolCallTurn(): void
    {
        $this->gateway
            ->streamed([], FakeAiGateway::response('', toolCalls: [$this->toolCall()]))
            ->streamed(['fait'], FakeAiGateway::response('fait'));
        $tool = new RecordingEchoTool();

        $events = $this->runTurn($this->registryWith($tool));

        $this->assertSame(['usage', 'tool_call', 'tool_result', 'text_delta', 'usage', 'done'], array_column($events, 'type'));
        $this->assertSame(1, $tool->executions);
        $this->assertCount(2, $this->gateway->requests);

        $secondRequest = $this->gateway->requests[1]->messages;
        $last = end($secondRequest);
        $this->assertSame(AiMessageRole::Tool, $last->role);
        $this->assertSame('tc_1', $last->toolCallId);
        $this->assertSame(['echo' => 'hi'], json_decode($last->content, true));
        $this->assertSame(AiMessageRole::Assistant, $secondRequest[1]->role);
        $this->assertSame('tc_1', $secondRequest[1]->toolCalls[0]->id);
    }

    public function testToolErrorIsSentBackToTheModel(): void
    {
        $this->gateway
            ->streamed([], FakeAiGateway::response('', toolCalls: [$this->toolCall('tc_1', [])]))
            ->streamed(['désolé'], FakeAiGateway::response('désolé'));

        $events = $this->runTurn($this->registryWith(new RecordingEchoTool(failing: true)));

        $this->assertSame('done', end($events)->type);
        $last = $this->gateway->requests[1]->messages;
        $this->assertSame(['error' => 'boom'], json_decode(end($last)->content, true));
    }

    public function testGenericExceptionFromToolIsRecoveredLoggedAndNeverShownToTheModel(): void
    {
        // a tool can throw a generic exception when it hits a Thelia
        // core service that needs a current HTTP request, absent in a CLI run.
        // The run goes on; the model learns that the tool failed, not why: the
        // message of such an exception can hold a path or a query.
        $this->gateway
            ->streamed([], FakeAiGateway::response('', toolCalls: [$this->toolCall('tc_1', [])]))
            ->streamed(['désolé'], FakeAiGateway::response('désolé'));
        $logger = new RecordingLogger();

        $events = $this->runTurn($this->registryWith(new RecordingEchoTool(failingWith: new \RuntimeException('No current request found in /var/www/secret.php'))), $logger);

        $this->assertSame('done', end($events)->type);
        $last = $this->gateway->requests[1]->messages;
        $content = end($last)->content;
        $this->assertSame(['error' => 'The tool failed unexpectedly.'], json_decode($content, true));
        $this->assertStringNotContainsString('secret.php', $content);

        $this->assertCount(1, $logger->records);
        $this->assertSame('error', $logger->records[0]['level']);
        $this->assertSame(\RuntimeException::class, $logger->records[0]['context']['exception']);
        $this->assertSame('No current request found in /var/www/secret.php', $logger->records[0]['context']['message']);
    }

    public function testUsageIsYieldedPerGatewayCallWithTheCostOfTheCore(): void
    {
        $this->gateway
            ->streamed([], new \Thelia\Domain\Ai\AiResponse('', null, [$this->toolCall()], new AiTokenUsage(100, 20), '0.00250000', 'ministral-3b-latest', 'mistral-main', AiFinishReason::ToolCalls, [], 41))
            ->streamed(['fait'], FakeAiGateway::response('fait', logId: 42));

        $events = $this->runTurn($this->registryWith(new RecordingEchoTool()));

        $usages = array_values(array_filter($events, static fn ($event): bool => $event->type === 'usage'));
        $this->assertSame(
            ['input_tokens' => 100, 'output_tokens' => 20, 'model' => 'ministral-3b-latest', 'cost' => '0.00250000', 'log_id' => 41],
            $usages[0]->payload,
        );
        $this->assertSame(42, $usages[1]->payload['log_id']);
    }

    public function testMaxIterationsGuard(): void
    {
        $loop = FakeAiGateway::response('', toolCalls: [$this->toolCall('tc_loop', ['text' => 'again'])]);
        for ($call = 0; $call < 5; ++$call) {
            $this->gateway->streamed([], $loop);
        }

        $events = $this->runTurn($this->registryWith(new RecordingEchoTool()));

        $this->assertSame('error', end($events)->type);
        $this->assertCount(5, $this->gateway->requests);
    }

    public function testAnActorGivenByTheCallerReachesTheGateway(): void
    {
        $this->gateway->streamed(['ok'], FakeAiGateway::response('ok'));

        $this->runTurn(new ToolRegistry(), actor: AiActor::system('commerceagents:run'));

        $this->assertSame('commerceagents:run', $this->gateway->requests[0]->actor?->identifier);
    }

    /**
     * @return iterable<string, array{\Throwable, string}>
     */
    public static function refusals(): iterable
    {
        yield 'inactive usage (a public chat without budget)' => [new InactiveAiUsageException('commerceagents.shopping_assistant'), 'unavailable'];
        yield 'budget spent' => [new AiBudgetExceededException('commerceagents.shopping_assistant', false), 'unavailable'];
        yield 'rate limit' => [new AiRateLimitExceededException('commerceagents.shopping_assistant', new \DateTimeImmutable('2026-10-28T10:00:00+00:00')), 'rate_limit'];
        yield 'guardrail' => [new AiGuardrailBlockedException(\Thelia\Domain\Ai\Guardrail\GuardrailVerdict::fail('mistral_moderation', \Thelia\Domain\Ai\Guardrail\GuardrailStage::Input, 'violence: secret reason')), 'refused'];
        yield 'provider down' => [new AiProviderUnavailableException('mistral-main', true, 'HTTP 503 from https://internal.example/v1'), 'provider_unavailable'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('refusals')]
    public function testARefusalOfTheGatewayBecomesOneGenericErrorEvent(\Throwable $refusal, string $reason): void
    {
        $this->gateway->answer($refusal);
        $logger = new RecordingLogger();

        $events = $this->runTurn(new ToolRegistry(), $logger);

        $this->assertSame(['error'], array_column($events, 'type'));
        $this->assertSame($reason, $events[0]->payload['reason']);
        $encoded = json_encode($events[0]->payload, \JSON_THROW_ON_ERROR);
        foreach (['secret reason', 'internal.example', 'HTTP 503', 'commerceagents.shopping_assistant'] as $leak) {
            $this->assertStringNotContainsString($leak, $encoded, 'the detail of a refusal never reaches the browser');
        }
        $this->assertCount(1, $logger->records, 'the detail goes to the log instead');
    }

    public function testTheRateLimitTellsWhenToComeBack(): void
    {
        $this->gateway->answer(new AiRateLimitExceededException('commerceagents.shopping_assistant', new \DateTimeImmutable('2026-10-28T10:00:00+00:00')));

        $events = $this->runTurn(new ToolRegistry());

        $this->assertSame('2026-10-28T10:00:00+00:00', $events[0]->payload['retry_after']);
    }

    public function testAnUndeclaredRequestIsABugOfTheModuleAndPropagates(): void
    {
        $this->gateway->answer(new AiUsageViolationException('commerceagents.shopping_assistant', 'it sends tools and the usage did not declare them.'));

        $this->expectException(AiUsageViolationException::class);

        $this->runTurn(new ToolRegistry());
    }

    public function testAStreamCutBeforeItsCompletionEndsWithAGenericError(): void
    {
        $this->gateway->streamOf([new TextDelta('Bon')]);

        $events = $this->runTurn(new ToolRegistry(), new RecordingLogger());

        $this->assertSame(['text_delta', 'error'], array_column($events, 'type'));
        $this->assertSame('error', $events[1]->payload['reason']);
    }

    public function testAnEventOfAKindToComeIsIgnored(): void
    {
        $this->gateway->streamOf([
            new class implements \Thelia\Domain\Ai\Stream\StreamEvent {},
            new TextDelta('ok'),
            new \Thelia\Domain\Ai\Stream\StreamCompleted(FakeAiGateway::response('ok')),
        ]);

        $events = $this->runTurn(new ToolRegistry());

        $this->assertSame(['text_delta', 'usage', 'done'], array_column($events, 'type'));
    }

    private function registryTool(string $name): AiToolDefinition
    {
        return new AiToolDefinition($name, 'A tool of the registry', ['type' => 'object', 'additionalProperties' => false, 'properties' => new \stdClass()]);
    }

    public function testTheToolsOfTheRegistryAreOfferedWithTheLocalOnes(): void
    {
        $this->aiTools = new FakeAiToolRegistry([$this->registryTool('commerceagents_get_categories')]);
        $this->gateway->streamed(['ok'], FakeAiGateway::response('ok'));

        $this->runTurn($this->registryWith(new RecordingEchoTool()));

        $this->assertSame(['commerceagents_get_categories', 'echo'], array_map(static fn ($tool): string => $tool->name, $this->gateway->requests[0]->tools));
        $this->assertSame('commerceagents.shopping_assistant', $this->aiTools->offeredFor[0]->usageId);
        $this->assertSame('commerceagents.conversation.7', $this->aiTools->offeredFor[0]->correlationId);
        $this->assertNull($this->aiTools->only[0], 'a context without capabilities does not narrow the offer');
    }

    public function testACallToARegistryToolGoesThroughTheRegistryNeverThroughTheLocalOnes(): void
    {
        $this->aiTools = new FakeAiToolRegistry([$this->registryTool('commerceagents_get_categories')], ['commerceagents_get_categories' => ['count' => 2]]);
        $this->gateway
            ->streamed([], FakeAiGateway::response('', toolCalls: [new AiToolCall('tc_9', 'commerceagents_get_categories', [])]))
            ->streamed(['fait'], FakeAiGateway::response('fait'));
        $local = new RecordingEchoTool();

        $events = $this->runTurn($this->registryWith($local));

        $this->assertSame(0, $local->executions);
        $this->assertSame(['commerceagents_get_categories'], array_map(static fn (AiToolCall $call): string => $call->name, $this->aiTools->calls));
        $result = array_values(array_filter($events, static fn ($event): bool => 'tool_result' === $event->type))[0];
        $this->assertSame(['count' => 2], $result->payload['result']);
        $last = $this->gateway->requests[1]->messages;
        $this->assertSame(['count' => 2], json_decode(end($last)->content, true));
        $this->assertSame('tc_9', end($last)->toolCallId);
    }

    public function testTheCapabilitiesOfADefinitionNarrowTheOfferOfTheRegistry(): void
    {
        $this->gateway->streamed(['ok'], FakeAiGateway::response('ok'));

        $this->runTurn(new ToolRegistry(), context: new ToolContext(isAdmin: true, agentDefinitionId: 7, capabilities: [Capability::CATALOG_READ]), usageId: AgentRuntime::MERCHANT_USAGE);

        $this->assertSame(
            ['commerceagents_get_inventory', 'commerceagents_get_pricing', 'commerceagents_get_listings', 'commerceagents_search_products', 'commerceagents_get_categories', 'commerceagents_get_product_details'],
            $this->aiTools->only[0],
        );
        $this->assertSame(AiAudience::Admin, $this->actors->askedFor);
    }
}
