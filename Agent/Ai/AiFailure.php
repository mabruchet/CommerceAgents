<?php

declare(strict_types=1);

namespace CommerceAgents\Agent\Ai;

use CommerceAgents\Agent\AgentEvent;
use Thelia\Domain\Ai\Exception\AiBudgetExceededException;
use Thelia\Domain\Ai\Exception\AiGuardrailBlockedException;
use Thelia\Domain\Ai\Exception\AiJurisdictionRefusedException;
use Thelia\Domain\Ai\Exception\AiProviderUnavailableException;
use Thelia\Domain\Ai\Exception\AiRateLimitExceededException;
use Thelia\Domain\Ai\Exception\InactiveAiUsageException;

/**
 * What a visitor or an administrator may learn about a refusal of the AI
 * gateway: a generic sentence and a reason code, never the message of the
 * exception, the guardrail verdict or the provider error (those stay in the
 * logs of the core).
 */
final readonly class AiFailure
{
    public const REASON_UNAVAILABLE = 'unavailable';
    public const REASON_RATE_LIMIT = 'rate_limit';
    public const REASON_REFUSED = 'refused';
    public const REASON_PROVIDER = 'provider_unavailable';
    public const REASON_ERROR = 'error';

    public const MESSAGE_UNEXPECTED = 'The assistant hit an unexpected error.';

    private function __construct(
        public string $reason,
        public string $message,
        /** @var array<string, mixed> */
        public array $extra = [],
    ) {
    }

    /**
     * Null for an exception that is a bug of the module (undeclared usage,
     * request outside its declaration): the caller lets it propagate.
     *
     * `$explained` is the sentence of the core for the exception, in the
     * language of the reader (AiFailureExplainer): only an administrator is
     * given it, as it names the connection and what to check. A visitor gets
     * the generic sentence.
     */
    public static function fromGatewayException(\Throwable $exception, ?string $explained = null): ?self
    {
        $failure = self::generic($exception);

        return $failure !== null && $explained !== null && $explained !== ''
            ? new self($failure->reason, $explained, $failure->extra)
            : $failure;
    }

    private static function generic(\Throwable $exception): ?self
    {
        return match (true) {
            $exception instanceof InactiveAiUsageException,
            $exception instanceof AiBudgetExceededException,
            $exception instanceof AiJurisdictionRefusedException => new self(self::REASON_UNAVAILABLE, 'The assistant is not available right now.'),
            $exception instanceof AiRateLimitExceededException => new self(
                self::REASON_RATE_LIMIT,
                'You are sending messages too fast. Please try again in a moment.',
                ['retry_after' => $exception->retryAfter?->format(\DATE_ATOM)],
            ),
            $exception instanceof AiGuardrailBlockedException => new self(self::REASON_REFUSED, 'This message cannot be processed.'),
            $exception instanceof AiProviderUnavailableException => new self(
                self::REASON_PROVIDER,
                'The assistant could not answer. Please try again.',
                ['retry' => $exception->retryable],
            ),
            default => null,
        };
    }

    public static function unexpected(): self
    {
        return new self(self::REASON_ERROR, self::MESSAGE_UNEXPECTED);
    }

    public function toEvent(): AgentEvent
    {
        return AgentEvent::error($this->message, $this->reason, $this->extra);
    }
}
