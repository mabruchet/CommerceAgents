<?php

declare(strict_types=1);

namespace CommerceAgents\Agent\Tool;

use Symfony\Component\DependencyInjection\Attribute\TaggedIterator;

class ToolRegistry
{
    /** @var array<string, ToolInterface> */
    private array $tools = [];

    /**
     * @param iterable<ToolInterface> $tools
     */
    public function __construct(
        #[TaggedIterator('commerce_agents.tool')] iterable $tools = [],
        private readonly ?AgentActionLoggerInterface $actionLogger = null,
    ) {
        foreach ($tools as $tool) {
            $this->register($tool);
        }
    }

    public function has(string $name): bool
    {
        return isset($this->tools[$name]);
    }

    public function register(ToolInterface $tool): void
    {
        $this->tools[$tool->getName()] = $tool;
    }

    /**
     * Every call — granted, denied or failing — goes through here for both
     * the chat and MCP call sites, so this is also where the agent action
     * audit log is written: what an agent can write must be
     * traceable before its write capabilities are ever extended.
     *
     * @param array<string, mixed> $args
     *
     * @return array<string, mixed>
     */
    public function execute(string $name, array $args, ToolContext $ctx): array
    {
        $tool = $this->tools[$name] ?? null;
        if ($tool === null) {
            $this->actionLogger?->log($name, null, AgentActionLoggerInterface::STATUS_ERROR, $ctx, $args, \sprintf('Unknown tool "%s"', $name));

            throw new ToolException(\sprintf('Unknown tool "%s"', $name));
        }

        if (!$this->isAllowed($tool, $ctx)) {
            $this->actionLogger?->log($name, $tool->getRequiredCapability(), AgentActionLoggerInterface::STATUS_DENIED, $ctx, $args);

            throw new ToolException(\sprintf('Tool "%s" not allowed in this context', $name));
        }

        try {
            $this->validateArguments($tool->getInputSchema(), $args, $name);
            $result = $tool->execute($args, $ctx);
        } catch (ToolException $exception) {
            $this->actionLogger?->log($name, $tool->getRequiredCapability(), AgentActionLoggerInterface::STATUS_ERROR, $ctx, $args, $exception->getMessage());

            throw $exception;
        }

        $status = isset($result['error']) ? AgentActionLoggerInterface::STATUS_ERROR : AgentActionLoggerInterface::STATUS_SUCCESS;
        $this->actionLogger?->log($name, $tool->getRequiredCapability(), $status, $ctx, $args, $result['error'] ?? null);

        return $result;
    }

    /**
     * The capabilities of an agent definition narrow what a tool allows, they never widen it: the rules of the
     * tool on the session (a visitor, his cart, his account) always apply, so a run, which has no visitor, is
     * never offered his tools.
     */
    public function isAllowed(ToolInterface $tool, ToolContext $ctx): bool
    {
        if ($ctx->capabilities !== null) {
            return $ctx->hasCapability($tool->getRequiredCapability()) && $tool->isAllowed($ctx);
        }

        return $tool->isAllowed($ctx);
    }

    /**
     * Specs of the tools allowed for this context, normalized as
     * {name, description, input_schema}. Tools the context cannot call
     * are never exposed to the LLM.
     *
     * @return list<array{name: string, description: string, input_schema: array<string, mixed>}>
     */
    public function getToolSpecs(ToolContext $ctx): array
    {
        $specs = [];
        foreach ($this->tools as $tool) {
            if (!$this->isAllowed($tool, $ctx)) {
                continue;
            }
            $specs[] = [
                'name' => $tool->getName(),
                'description' => $tool->getDescription(),
                'input_schema' => $tool->getInputSchema(),
            ];
        }

        return $specs;
    }

    /**
     * @param array<string, mixed> $schema
     * @param array<string, mixed> $args
     */
    private function validateArguments(array $schema, array $args, string $toolName): void
    {
        foreach ($schema['required'] ?? [] as $field) {
            if (!\array_key_exists($field, $args)) {
                throw new ToolException(\sprintf('Tool "%s": missing required argument "%s"', $toolName, $field));
            }
        }

        foreach ($schema['properties'] ?? [] as $field => $definition) {
            if (!\array_key_exists($field, $args)) {
                continue;
            }
            $expected = $definition['type'] ?? null;
            if ($expected !== null && !$this->matchesType($args[$field], $expected)) {
                throw new ToolException(\sprintf('Tool "%s": argument "%s" must be of type %s', $toolName, $field, $expected));
            }
        }
    }

    private function matchesType(mixed $value, string $type): bool
    {
        return match ($type) {
            'string' => \is_string($value),
            'number' => \is_int($value) || \is_float($value),
            'integer' => \is_int($value),
            'boolean' => \is_bool($value),
            'array' => \is_array($value),
            default => true,
        };
    }
}
