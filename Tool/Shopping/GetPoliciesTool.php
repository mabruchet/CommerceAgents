<?php

declare(strict_types=1);

namespace CommerceAgents\Tool\Shopping;

use CommerceAgents\Agent\Tool\ToolContext;
use CommerceAgents\Tool\Shopping\Gateway\PolicyGatewayInterface;
use Thelia\Domain\Ai\AiAudience;
use Thelia\Domain\Ai\Tool\AiReadToolInterface;
use Thelia\Domain\Ai\Tool\AiToolContext;
use Thelia\Domain\Ai\Tool\AsAiTool;
use Thelia\Domain\Ai\Tool\Exception\AiToolFailedException;

#[AsAiTool(
    name: 'commerceagents_get_policies',
    description: 'Get the store policies: terms of sale, shipping and return conditions.',
    audiences: [AiAudience::Public, AiAudience::Customer],
)]
final readonly class GetPoliciesTool implements AiReadToolInterface
{
    public function __construct(
        private PolicyGatewayInterface $policyGateway,
    ) {
    }

    public function inputSchema(): array
    {
        return ['type' => 'object', 'additionalProperties' => false, 'properties' => new \stdClass(), 'required' => []];
    }

    public function execute(array $arguments, AiToolContext $context): array
    {
        $toolContext = ToolContext::fromAiContext($context);

        $policies = $this->policyGateway->getPolicies($toolContext->locale);

        if ($policies === []) {
            throw new AiToolFailedException('No policy content configured');
        }

        return ['policies' => $policies];
    }
}
