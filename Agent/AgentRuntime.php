<?php

declare(strict_types=1);

namespace CommerceAgents\Agent;

use CommerceAgents\Agent\Ai\AiFailure;
use CommerceAgents\Agent\Ai\AiMessageConverter;
use CommerceAgents\Agent\History\LlmMessage;
use CommerceAgents\Agent\Tool\RegistryToolCapabilities;
use CommerceAgents\Agent\Tool\ToolContext;
use CommerceAgents\Agent\Tool\ToolException;
use CommerceAgents\Agent\Tool\ToolRegistry;
use Psr\Log\LoggerInterface;
use Thelia\Domain\Ai\AiActor;
use Thelia\Domain\Ai\AiActorResolverInterface;
use Thelia\Domain\Ai\AiAudience;
use Thelia\Domain\Ai\AiCapability;
use Thelia\Domain\Ai\AiFinishReason;
use Thelia\Domain\Ai\AiGatewayInterface;
use Thelia\Domain\Ai\AiMessage;
use Thelia\Domain\Ai\AiRequest;
use Thelia\Domain\Ai\AiTier;
use Thelia\Domain\Ai\AiToolCall;
use Thelia\Domain\Ai\AiToolDefinition;
use Thelia\Domain\Ai\AiTransparency;
use Thelia\Domain\Ai\AsAiUsage;
use Thelia\Domain\Ai\Exception\AiExceptionInterface;
use Thelia\Domain\Ai\Guardrail\GuardrailMode;
use Thelia\Domain\Ai\Service\AiFailureExplainer;
use Thelia\Domain\Ai\Stream\StreamCompleted;
use Thelia\Domain\Ai\Stream\TextDelta;
use Thelia\Domain\Ai\Tool\AiToolContext;
use Thelia\Domain\Ai\Tool\AiToolRegistryInterface;

/**
 * The one caller of the AI gateway: the chat of the visitors, the chat of the
 * merchant and the runs of the agents all stream a turn through here, each
 * under its own usage so the merchant can budget, limit or switch them off
 * separately. The public usage stays inactive until the merchant gives it a
 * budget.
 */
#[AsAiUsage(
    id: self::SHOPPING_USAGE,
    purpose: 'Answers the questions of the visitors of the shop about the catalogue, their cart and their orders.',
    audience: AiAudience::Public,
    tier: AiTier::Fast,
    capabilities: [AiCapability::Tools, AiCapability::Streaming],
    transparency: AiTransparency::Interactive,
    guardrails: ['mistral_moderation' => GuardrailMode::Annotate],
)]
#[AsAiUsage(
    id: self::MERCHANT_USAGE,
    purpose: 'Helps the administrators of the shop read their data and prepare changes, in a chat of the back office.',
    audience: AiAudience::Admin,
    tier: AiTier::Standard,
    capabilities: [AiCapability::Tools, AiCapability::Streaming],
    transparency: AiTransparency::Interactive,
)]
#[AsAiUsage(
    id: self::RUN_USAGE,
    purpose: 'Carries out the missions of the scheduled and triggered agents of the shop, without anybody in front of the screen.',
    audience: AiAudience::Admin,
    tier: AiTier::Standard,
    capabilities: [AiCapability::Tools, AiCapability::Streaming],
)]
final readonly class AgentRuntime
{
    public const SHOPPING_USAGE = 'commerceagents.shopping_assistant';
    public const MERCHANT_USAGE = 'commerceagents.merchant_assistant';
    public const RUN_USAGE = 'commerceagents.agent_run';

    public const DEFAULT_MAX_ITERATIONS = 5;
    public const DEFAULT_MAX_OUTPUT_TOKENS = 1024;

    private const AUDIENCES = [
        self::SHOPPING_USAGE => AiAudience::Public,
        self::MERCHANT_USAGE => AiAudience::Admin,
        self::RUN_USAGE => AiAudience::Admin,
    ];

    /**
     * @param ToolRegistry $localTools the tools that act with the session of the visitor (cart, newsletter, own
     *                                 orders): they are not in the registry of the core, so they do not reach the MCP server
     */
    public function __construct(
        private AiGatewayInterface $gateway,
        private AiToolRegistryInterface $registryTools,
        private ToolRegistry $localTools,
        private AiActorResolverInterface $actors,
        private ?LoggerInterface $logger = null,
        private ?AiFailureExplainer $failureExplainer = null,
    ) {
    }

    /**
     * Runs one full conversation turn: streams the answer of the gateway,
     * executes requested tools and feeds results back until the model ends
     * its turn. A refusal of the gateway ends the turn with one generic
     * error event; the detail stays in the AI usage log of the core.
     *
     * @param LlmMessage[] $history the stored conversation, ending on the message to answer
     * @param string       $usageId one of the *_USAGE constants
     *
     * @return \Generator<AgentEvent>
     */
    public function runTurn(
        array $history,
        string $system,
        ToolContext $ctx,
        string $usageId,
        ?string $correlationId = null,
        ?AiActor $actor = null,
        int $maxIterations = self::DEFAULT_MAX_ITERATIONS,
        int $maxOutputTokens = self::DEFAULT_MAX_OUTPUT_TOKENS,
    ): \Generator {
        // The registry offers what the audience of the usage and the rights of the actor allow, read now; the
        // capabilities of the agent definition only narrow that offer.
        $actor ??= $this->actors->resolve(self::AUDIENCES[$usageId] ?? null);
        $only = RegistryToolCapabilities::namesFor($ctx->capabilities);
        if (null === $only && self::MERCHANT_USAGE === $usageId && null === $ctx->agentDefinitionId) {
            // The merchant chat has no agent definition, so no channel to send to: its offer leaves those tools out.
            $only = array_values(array_filter(
                array_map(static fn ($descriptor): string => $descriptor->name, $this->registryTools->describe()),
                static fn (string $name): bool => !\in_array($name, RegistryToolCapabilities::AGENT_ONLY, true),
            ));
        }
        $offer = $this->registryTools->offer(new AiToolContext($actor, $usageId, $correlationId, $ctx->locale), $only);
        $tools = [
            ...$offer->definitions,
            ...array_map(
                static fn (array $spec): AiToolDefinition => new AiToolDefinition($spec['name'], $spec['description'], $spec['input_schema']),
                $this->localTools->getToolSpecs($ctx),
            ),
        ];
        $messages = AiMessageConverter::fromHistory($history);

        for ($iteration = 0; $iteration < $maxIterations; ++$iteration) {
            $request = new AiRequest(
                usageId: $usageId,
                messages: $messages,
                system: $system,
                tools: $tools,
                maxOutputTokens: $maxOutputTokens,
                correlationId: $correlationId,
                actor: $actor,
            );

            $response = null;

            try {
                foreach ($this->gateway->stream($request) as $event) {
                    if ($event instanceof TextDelta) {
                        yield AgentEvent::textDelta($event->text);
                    } elseif ($event instanceof StreamCompleted) {
                        $response = $event->response;
                    }
                    // Any other event is one a later 3.x adds: ignored.
                }
            } catch (AiExceptionInterface $exception) {
                // An administrator reads the sentence of the core (which connection, what to check); a visitor
                // only ever gets the generic one.
                $failure = AiFailure::fromGatewayException(
                    $exception,
                    $ctx->isAdmin ? $this->failureExplainer?->explain($exception, $ctx->locale) : null,
                );
                if ($failure === null) {
                    throw $exception;
                }

                $this->logger?->info('[commerce-agents] the AI gateway refused the call', [
                    'usage' => $usageId,
                    'reason' => $failure->reason,
                    'exception' => $exception::class,
                    'detail' => $exception->getMessage(),
                ]);

                yield $failure->toEvent();

                return;
            }

            if ($response === null) {
                $this->logger?->warning('[commerce-agents] the AI stream ended without its completion', ['usage' => $usageId]);

                yield AiFailure::unexpected()->toEvent();

                return;
            }

            yield AgentEvent::usage(
                $response->tokenUsage->inputTokens,
                $response->tokenUsage->outputTokens,
                $response->model,
                $response->cost,
                $response->logId,
            );

            // The completion carries the calls the model asked for: the
            // ToolCallReceived events announced them, they need no second list.
            $toolCalls = $response->toolCalls;
            if ($response->finishReason !== AiFinishReason::ToolCalls || $toolCalls === []) {
                yield AgentEvent::done();

                return;
            }

            $messages[] = AiMessage::fromResponse($response);

            foreach ($toolCalls as $toolCall) {
                yield AgentEvent::toolCall($toolCall);

                if ($this->localTools->has($toolCall->name)) {
                    $result = $this->executeLocalTool($toolCall, $ctx);
                    $message = AiMessage::toolResult($toolCall->id, $result);
                } else {
                    $registryResult = $this->registryTools->call($toolCall, $offer->context);
                    $result = $registryResult->content;
                    $message = $registryResult->toMessage($toolCall->id);
                }

                yield AgentEvent::toolResult($toolCall->id, $toolCall->name, $result);

                $messages[] = $message;
            }
        }

        $this->logger?->warning('[commerce-agents] the turn stopped on the limit of tool iterations', ['usage' => $usageId, 'iterations' => $maxIterations]);

        yield AiFailure::unexpected()->toEvent();
    }

    /**
     * @return array<string, mixed>
     */
    private function executeLocalTool(AiToolCall $toolCall, ToolContext $ctx): array
    {
        try {
            return $this->localTools->execute($toolCall->name, $toolCall->arguments, $ctx);
        } catch (ToolException $exception) {
            return ['error' => $exception->getMessage()];
        } catch (\Throwable $exception) {
            // MYO-382: a generic exception (e.g. a Thelia core service
            // implicitly depending on a current HTTP request, absent in a
            // pure-CLI cron run) must fail this tool call, not the whole run.
            // Its message can hold a path or a query: the model only learns
            // that the tool failed, the detail goes to the log.
            $this->logger?->error(\sprintf('[commerce-agents] tool "%s" crashed with an unexpected exception', $toolCall->name), [
                'tool' => $toolCall->name,
                'exception' => $exception::class,
                'message' => $exception->getMessage(),
                'trace' => $exception->getTraceAsString(),
            ]);

            return ['error' => 'The tool failed unexpectedly.'];
        }
    }
}
