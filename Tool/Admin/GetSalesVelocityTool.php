<?php

declare(strict_types=1);

namespace CommerceAgents\Tool\Admin;

use CommerceAgents\Agent\Tool\ToolContext;
use CommerceAgents\Tool\Admin\Gateway\SalesVelocityGatewayInterface;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Domain\Ai\Tool\AiReadToolInterface;
use Thelia\Domain\Ai\Tool\AiToolContext;
use Thelia\Domain\Ai\Tool\AiToolRisk;
use Thelia\Domain\Ai\Tool\AsAiTool;
use Thelia\Domain\Ai\Tool\Exception\AiToolFailedException;

#[AsAiTool(
    name: 'commerceagents_get_sales_velocity',
    description: 'Get the sales velocity (units sold per week) of one product variant over a sliding window '
            .'ending today. Use pse_id from commerceagents_get_inventory. Never invent a figure: always quote '
            .'velocity_per_week exactly as returned.',
    resource: AdminResources::ORDER,
    access: AccessManager::VIEW,
    risks: [AiToolRisk::PrivateData],
)]
final readonly class GetSalesVelocityTool implements AiReadToolInterface
{
    private const DEFAULT_WEEKS = 4;
    private const MAX_WEEKS = 12;

    public function __construct(
        private SalesVelocityGatewayInterface $salesVelocityGateway,
    ) {
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => [
                'pse_id' => ['type' => 'integer', 'description' => 'Variant id as returned by commerceagents_get_inventory'],
                'weeks' => ['type' => 'integer', 'description' => 'Sliding window size in weeks (default 4, max 12)'],
            ],
            'required' => ['pse_id'],
        ];
    }

    public function execute(array $arguments, AiToolContext $context): array
    {
        $toolContext = ToolContext::fromAiContext($context);

        $weeks = min(max(1, (int) ($arguments['weeks'] ?? self::DEFAULT_WEEKS)), self::MAX_WEEKS);

        $velocity = $this->salesVelocityGateway->getSalesVelocity((int) $arguments['pse_id'], $weeks, $toolContext);

        if (isset($velocity['error'])) {
            throw new AiToolFailedException((string) $velocity['error']);
        }

        return ['velocity' => $velocity];
    }
}
