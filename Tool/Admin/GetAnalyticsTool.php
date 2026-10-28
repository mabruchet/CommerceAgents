<?php

declare(strict_types=1);

namespace CommerceAgents\Tool\Admin;

use CommerceAgents\Agent\Tool\ToolContext;
use CommerceAgents\Tool\Admin\Gateway\AnalyticsGatewayInterface;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Domain\Ai\Tool\AiReadToolInterface;
use Thelia\Domain\Ai\Tool\AiToolContext;
use Thelia\Domain\Ai\Tool\AiToolRisk;
use Thelia\Domain\Ai\Tool\AsAiTool;

#[AsAiTool(
    name: 'commerceagents_get_analytics',
    description: 'Get store sales analytics over a sliding period: revenue, order count, '
            .'top selling products and order status breakdown. Never invent figures: '
            .'always quote numbers exactly as returned.',
    resource: AdminResources::ORDER,
    access: AccessManager::VIEW,
    risks: [AiToolRisk::PrivateData],
)]
final readonly class GetAnalyticsTool implements AiReadToolInterface
{
    private const DEFAULT_PERIOD_DAYS = 30;
    private const MAX_PERIOD_DAYS = 365;

    public function __construct(
        private AnalyticsGatewayInterface $analyticsGateway,
    ) {
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => [
                'period_days' => ['type' => 'integer', 'description' => 'Sliding period in days (default 30, max 365)'],
            ],
        ];
    }

    public function execute(array $arguments, AiToolContext $context): array
    {
        $toolContext = ToolContext::fromAiContext($context);

        $periodDays = min(max(1, (int) ($arguments['period_days'] ?? self::DEFAULT_PERIOD_DAYS)), self::MAX_PERIOD_DAYS);

        return ['analytics' => $this->analyticsGateway->getSalesAnalytics($periodDays, $toolContext)];
    }
}
