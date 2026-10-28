<?php

declare(strict_types=1);

namespace CommerceAgents\Service;

use CommerceAgents\Agent\AgentEvent;
use CommerceAgents\Agent\AgentRuntime;
use CommerceAgents\Agent\Ai\AiFailure;
use CommerceAgents\Agent\Tool\ToolContext;
use CommerceAgents\Model\AgentConversation;
use CommerceAgents\Service\Suggestion\QuickReplySuggestionResolver;
use CommerceAgents\Service\Suggestion\Suggestion;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Thelia\Domain\Ai\AiActor;

final readonly class ChatStreamer
{
    public function __construct(
        private ConversationService $conversationService,
        private SessionFreezer $sessionFreezer,
        private AgentRuntime $runtime,
        private QuickReplySuggestionResolver $suggestionResolver,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Streams a full agent turn as live SSE, persisting assistant messages and
     * tool calls along the way.
     *
     * The request session is frozen (in-memory copy) before streaming starts:
     * the shopping tools read the session (currency, cart, tax country) while
     * the body is already streaming, and any native session restart at that
     * point would abort the turn. Callers must warm up whatever needs to
     * persist in the real session (session cart) BEFORE calling stream().
     * A broken turn still leaves a replayable history thanks to
     * HistorySanitizer on the read side.
     *
     * The turn goes through the AI gateway of the core under `$usageId`: it
     * decides whether the usage runs (budget, rate limit, guardrails) and logs
     * the call and its cost. Whatever it refuses reaches the browser as one
     * generic `error` event, never as the message of an exception.
     *
     * @param \CommerceAgents\Agent\History\LlmMessage[] $history
     */
    public function stream(
        array $history,
        string $system,
        ToolContext $toolContext,
        string $usageId,
        AgentConversation $conversation,
        string $userMessage = '',
        ?AiActor $actor = null,
    ): StreamedResponse {
        $this->sessionFreezer->freeze();

        $response = new StreamedResponse(function () use ($history, $system, $toolContext, $usageId, $actor, $conversation, $userMessage): void {
            $assistantText = '';
            $model = null;
            // Usage reported by the provider for the LLM call in progress; it is
            // credited to the next persisted assistant message (the runtime emits
            // it before the tool calls of the same call).
            $pendingTokensIn = 0;
            $pendingTokensOut = 0;
            $pendingCost = null;
            // Fed to the quick-reply resolver once the turn ends (MYO-283): the
            // last tool call of the turn is what drives intent detection.
            $toolCalls = [];

            try {
                foreach ($this->runtime->runTurn($history, $system, $toolContext, $usageId, 'commerceagents.conversation.'.$conversation->getId(), $actor) as $event) {
                    if ($event->type === AgentEvent::TEXT_DELTA) {
                        $assistantText .= $event->payload['text'];
                    } elseif ($event->type === AgentEvent::USAGE) {
                        $pendingTokensIn += $event->payload['input_tokens'];
                        $pendingTokensOut += $event->payload['output_tokens'];
                        $pendingCost = ($pendingCost ?? 0.0) + (float) $event->payload['cost'];
                        $model = $event->payload['model'];

                        // The browser never learns tokens, model or cost.
                        continue;
                    } elseif ($event->type === AgentEvent::TOOL_CALL) {
                        $this->conversationService->appendMessage(
                            $conversation->getId(),
                            'assistant',
                            $assistantText,
                            [['id' => $event->payload['id'], 'name' => $event->payload['name'], 'arguments' => $event->payload['arguments']]],
                            $pendingTokensIn,
                            $pendingTokensOut,
                            $model,
                            $pendingCost,
                        );
                        $assistantText = '';
                        $pendingTokensIn = 0;
                        $pendingTokensOut = 0;
                        $pendingCost = null;
                    } elseif ($event->type === AgentEvent::TOOL_RESULT) {
                        $toolCalls[] = ['name' => $event->payload['name'], 'result' => $event->payload['result']];
                        $this->conversationService->appendMessage(
                            $conversation->getId(),
                            'tool',
                            json_encode($event->payload['result'], \JSON_THROW_ON_ERROR),
                            ['tool_call_id' => $event->payload['id']],
                        );
                    }

                    if ($event->type === AgentEvent::DONE && !$toolContext->isAdmin) {
                        // MYO-283: quick replies are a front (shopping) chat feature only —
                        // the merchant back-office chat (MerchantChatController) never asked
                        // for this and keeps its original bare "done" payload.
                        $resolved = $this->suggestionResolver->resolve($toolContext, $toolCalls, $userMessage);
                        $this->emit($event->type, [
                            'suggestions' => array_map(
                                static fn (Suggestion $suggestion): array => $suggestion->toArray(),
                                $resolved['suggestions'],
                            ),
                            'defaultState' => $resolved['isDefaultIntent'],
                        ]);
                    } else {
                        $this->emit($event->type, $event->payload);
                    }
                }
            } catch (\Throwable $exception) {
                $this->logger->error('[commerce-agents] the chat turn crashed', [
                    'conversation_id' => $conversation->getId(),
                    'exception' => $exception::class,
                    'message' => $exception->getMessage(),
                    'trace' => $exception->getTraceAsString(),
                ]);
                $this->emit(AgentEvent::ERROR, ['message' => AiFailure::MESSAGE_UNEXPECTED, 'reason' => AiFailure::REASON_ERROR]);
            }

            if ($assistantText !== '') {
                $this->conversationService->appendMessage($conversation->getId(), 'assistant', $assistantText, null, $pendingTokensIn, $pendingTokensOut, $model, $pendingCost);
            } elseif ($pendingTokensIn > 0 || $pendingTokensOut > 0) {
                $this->conversationService->addTokensToLatestAssistantMessage($conversation->getId(), $pendingTokensIn, $pendingTokensOut, $model, $pendingCost);
            }
        });

        $response->headers->set('Content-Type', 'text/event-stream');
        $response->headers->set('Cache-Control', 'no-cache');
        $response->headers->set('X-Accel-Buffering', 'no');

        return $response;
    }

    private function emit(string $type, array $payload): void
    {
        echo 'event: '.$type."\n";
        echo 'data: '.json_encode($payload, \JSON_THROW_ON_ERROR)."\n\n";

        if (ob_get_level() > 0) {
            ob_flush();
        }
        flush();
    }
}
