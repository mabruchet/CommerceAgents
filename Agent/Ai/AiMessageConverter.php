<?php

declare(strict_types=1);

namespace CommerceAgents\Agent\Ai;

use CommerceAgents\Agent\History\LlmMessage;
use Thelia\Domain\Ai\AiMessage;
use Thelia\Domain\Ai\AiToolCall;

/**
 * Turns the stored conversation (already cleaned by HistorySanitizer) into the
 * messages of the gateway, which refuses what a provider would refuse: a blank
 * turn, a tool result without its call, a request that ends on the assistant.
 */
final readonly class AiMessageConverter
{
    /**
     * @param LlmMessage[] $history
     *
     * @return list<AiMessage>
     */
    public static function fromHistory(array $history): array
    {
        $messages = [];
        $calledIds = [];

        foreach ($history as $message) {
            if ($message->role === 'tool') {
                if ($message->toolCallId !== null && isset($calledIds[$message->toolCallId])) {
                    $messages[] = AiMessage::toolResult($message->toolCallId, $message->toolResult ?? []);
                }

                continue;
            }

            if ($message->role === 'assistant') {
                $calls = array_map(
                    static fn ($call): AiToolCall => new AiToolCall($call->id, $call->name, $call->arguments),
                    $message->toolCalls,
                );

                if (trim($message->content) === '' && $calls === []) {
                    continue;
                }

                foreach ($calls as $call) {
                    $calledIds[$call->id] = true;
                }
                $messages[] = AiMessage::assistant($message->content, $calls);

                continue;
            }

            if (trim($message->content) !== '') {
                $messages[] = AiMessage::user($message->content);
            }
        }

        return $messages;
    }
}
