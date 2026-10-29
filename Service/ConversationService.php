<?php

declare(strict_types=1);

namespace CommerceAgents\Service;

use CommerceAgents\Agent\History\HistorySanitizer;
use CommerceAgents\Agent\History\LlmMessage;
use CommerceAgents\Agent\History\LlmToolCall;
use CommerceAgents\Model\AgentConversation;
use CommerceAgents\Model\AgentConversationQuery;
use CommerceAgents\Model\AgentMessage;
use CommerceAgents\Model\AgentMessageQuery;
use Propel\Runtime\ActiveQuery\Criteria;

final readonly class ConversationService
{
    public function getOrCreate(string $type, string $sessionRef, ?int $customerId, string $locale, ?int $adminId = null): AgentConversation
    {
        $conversation = AgentConversationQuery::create()
            ->filterByType($type)
            ->filterBySessionRef($sessionRef)
            ->orderById(Criteria::DESC)
            ->findOne();

        // A session id can outlive the identity that created it (login,
        // logout, a shared/reused session, or session fixation): reusing a
        // conversation keyed on sessionRef alone would hand the new visitor
        // the previous one's history (orders, profile, ...) via the LLM
        // context. Re-scope on the actual identity every time.
        if ($conversation !== null
            && $conversation->getCustomerId() === $customerId
            && $conversation->getAdminId() === $adminId
        ) {
            return $conversation;
        }

        $conversation = (new AgentConversation())
            ->setType($type)
            ->setSessionRef($sessionRef)
            ->setCustomerId($customerId)
            ->setAdminId($adminId)
            ->setLocale($locale);
        $conversation->save();

        return $conversation;
    }

    /**
     * @param list<array{id: string, name: string, arguments: array<string, mixed>}>|array{tool_call_id: string}|null $toolCalls for an assistant message: list of {id, name, arguments};
     *                                                                                                                           for a tool message: {tool_call_id: string}
     */
    public function appendMessage(
        int $conversationId,
        string $role,
        string $content,
        ?array $toolCalls = null,
    ): AgentMessage {
        $message = (new AgentMessage())
            ->setConversationId($conversationId)
            ->setRole($role)
            ->setContent($content)
            ->setToolCalls($toolCalls !== null ? json_encode($toolCalls, \JSON_THROW_ON_ERROR) : null);
        $message->save();

        return $message;
    }

    /**
     * @return LlmMessage[]
     */
    public function getHistory(int $conversationId, int $limit = 40): array
    {
        $rows = AgentMessageQuery::create()
            ->filterByConversationId($conversationId)
            ->orderById(Criteria::DESC)
            ->limit($limit)
            ->find()
            ->getData();

        $history = [];
        foreach (array_reverse($rows) as $row) {
            $history[] = $this->toLlmMessage($row);
        }

        return HistorySanitizer::sanitize($history);
    }

    private function toLlmMessage(AgentMessage $message): LlmMessage
    {
        $toolCalls = $message->getToolCalls() !== null
            ? json_decode($message->getToolCalls(), true)
            : null;

        return match ($message->getRole()) {
            'assistant' => LlmMessage::assistant(
                (string) $message->getContent(),
                array_map(
                    static fn (array $call): LlmToolCall => new LlmToolCall(
                        id: $call['id'],
                        name: $call['name'],
                        arguments: $call['arguments'] ?? [],
                    ),
                    $toolCalls ?? [],
                ),
            ),
            'tool' => LlmMessage::toolResult(
                (string) ($toolCalls['tool_call_id'] ?? ''),
                json_decode((string) $message->getContent(), true) ?? [],
            ),
            default => LlmMessage::user((string) $message->getContent()),
        };
    }
}
