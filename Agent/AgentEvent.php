<?php

declare(strict_types=1);

namespace CommerceAgents\Agent;

use CommerceAgents\Agent\Ai\AiFailure;
use Thelia\Domain\Ai\AiToolCall;

final readonly class AgentEvent
{
    public const TEXT_DELTA = 'text_delta';
    public const TOOL_CALL = 'tool_call';
    public const TOOL_RESULT = 'tool_result';
    public const USAGE = 'usage';
    public const DONE = 'done';
    public const ERROR = 'error';

    /**
     * @param array<string, mixed> $payload
     */
    public function __construct(
        public string $type,
        public array $payload = [],
    ) {
    }

    public static function textDelta(string $text): self
    {
        return new self(type: self::TEXT_DELTA, payload: ['text' => $text]);
    }

    public static function toolCall(AiToolCall $toolCall): self
    {
        return new self(type: self::TOOL_CALL, payload: [
            'id' => $toolCall->id,
            'name' => $toolCall->name,
            'arguments' => $toolCall->arguments,
        ]);
    }

    /**
     * @param array<string, mixed> $result
     */
    public static function toolResult(string $toolCallId, string $toolName, array $result): self
    {
        return new self(type: self::TOOL_RESULT, payload: [
            'id' => $toolCallId,
            'name' => $toolName,
            'result' => $result,
        ]);
    }

    /**
     * Usage of one gateway call. Never sent to the browser: the cost belongs
     * to the AI usage log of the core, the copy kept here only feeds the
     * message rows.
     */
    public static function usage(int $inputTokens, int $outputTokens, ?string $model = null, ?string $cost = null, ?int $logId = null): self
    {
        return new self(type: self::USAGE, payload: [
            'input_tokens' => $inputTokens,
            'output_tokens' => $outputTokens,
            'model' => $model,
            'cost' => $cost,
            'log_id' => $logId,
        ]);
    }

    public static function done(): self
    {
        return new self(type: self::DONE);
    }

    /**
     * @param string               $reason one of AiFailure::REASON_*, lets a caller tell a switched-off assistant from a crash
     * @param array<string, mixed> $extra  for example retry_after
     */
    public static function error(string $message, string $reason = AiFailure::REASON_ERROR, array $extra = []): self
    {
        return new self(type: self::ERROR, payload: ['message' => $message, 'reason' => $reason, ...$extra]);
    }
}
