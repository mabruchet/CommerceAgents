<?php

declare(strict_types=1);

namespace CommerceAgents\Tests\Support;

use Thelia\Domain\Ai\AiMessage;
use Thelia\Domain\Ai\AiToolCall;
use Thelia\Domain\Ai\AiToolDefinition;
use Thelia\Domain\Ai\Tool\AiToolCallStatus;
use Thelia\Domain\Ai\Tool\AiToolContext;
use Thelia\Domain\Ai\Tool\AiToolOffer;
use Thelia\Domain\Ai\Tool\AiToolRegistryInterface;
use Thelia\Domain\Ai\Tool\AiToolResult;

/**
 * The tool registry of the core as the unit tests see it: it offers the definitions it was given and answers each
 * call with the queued content, and keeps what it was asked.
 */
final class FakeAiToolRegistry implements AiToolRegistryInterface
{
    /** @var list<AiToolContext> */
    public array $offeredFor = [];

    /** @var list<list<string>|null> */
    public array $only = [];

    /** @var list<AiToolCall> */
    public array $calls = [];

    /**
     * @param list<AiToolDefinition>        $definitions
     * @param array<string, array<mixed>>   $contents    content answered per tool name
     */
    public function __construct(private array $definitions = [], private array $contents = [])
    {
    }

    public function offer(AiToolContext $context, ?array $only = null): AiToolOffer
    {
        $this->offeredFor[] = $context;
        $this->only[] = $only;

        $definitions = array_values(array_filter(
            $this->definitions,
            static fn (AiToolDefinition $definition): bool => null === $only || \in_array($definition->name, $only, true),
        ));

        return new AiToolOffer($definitions, $context->withOfferedTools(array_map(static fn (AiToolDefinition $definition): string => $definition->name, $definitions)), false);
    }

    public function call(AiToolCall $call, AiToolContext $context): AiToolResult
    {
        $this->calls[] = $call;

        return new AiToolResult(AiToolCallStatus::Succeeded, $this->contents[$call->name] ?? ['ok' => true], null, 1);
    }

    public function answer(array $calls, AiToolContext $context): array
    {
        return array_map(fn (AiToolCall $call): AiMessage => $this->call($call, $context)->toMessage($call->id), $calls);
    }

    public function describe(): array
    {
        return [];
    }
}
