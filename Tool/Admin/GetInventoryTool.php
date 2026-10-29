<?php

declare(strict_types=1);

namespace CommerceAgents\Tool\Admin;

use CommerceAgents\Agent\Tool\ToolContext;
use CommerceAgents\Tool\Admin\Gateway\CatalogAdminGatewayInterface;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Domain\Ai\Tool\AiReadToolInterface;
use Thelia\Domain\Ai\Tool\AiToolContext;
use Thelia\Domain\Ai\Tool\AiToolRisk;
use Thelia\Domain\Ai\Tool\AsAiTool;

#[AsAiTool(
    name: 'commerceagents_get_inventory',
    description: 'List product variants with their stock quantity, lowest stock first. '
            .'Use low_stock_threshold to only get variants at or below a quantity.',
    resource: AdminResources::PRODUCT,
    access: AccessManager::VIEW,
    risks: [AiToolRisk::PrivateData],
)]
final readonly class GetInventoryTool implements AiReadToolInterface
{
    private const DEFAULT_LIMIT = 20;
    private const MAX_LIMIT = 100;

    public function __construct(
        private CatalogAdminGatewayInterface $catalogAdminGateway,
    ) {
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => [
                'low_stock_threshold' => ['type' => 'number', 'description' => 'Only variants with stock at or below this value'],
                'limit' => ['type' => 'integer', 'description' => 'Max results (default 20, max 100)'],
            ],
        ];
    }

    public function execute(array $arguments, AiToolContext $context): array
    {
        $toolContext = ToolContext::fromAiContext($context);

        $inventory = $this->catalogAdminGateway->getInventory(
            lowStockThreshold: isset($arguments['low_stock_threshold']) ? (float) $arguments['low_stock_threshold'] : null,
            limit: min(max(1, (int) ($arguments['limit'] ?? self::DEFAULT_LIMIT)), self::MAX_LIMIT),
            ctx: $toolContext,
        );

        return ['count' => \count($inventory), 'inventory' => $inventory];
    }
}
