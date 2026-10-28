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
use Thelia\Domain\Ai\Tool\Exception\AiToolFailedException;

#[AsAiTool(
    name: 'commerceagents_get_pricing',
    description: 'Get the catalog prices of one product, per variant: pre-tax price, promo price '
            .'and promo flag in the store default currency.',
    resource: AdminResources::PRODUCT,
    access: AccessManager::VIEW,
    risks: [AiToolRisk::PrivateData],
)]
final readonly class GetPricingTool implements AiReadToolInterface
{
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
                'product_id' => ['type' => 'integer', 'description' => 'Product id as returned by commerceagents_get_listings'],
            ],
            'required' => ['product_id'],
        ];
    }

    public function execute(array $arguments, AiToolContext $context): array
    {
        $toolContext = ToolContext::fromAiContext($context);

        $pricing = $this->catalogAdminGateway->getPricing((int) $arguments['product_id'], $toolContext);

        if ($pricing === null) {
            throw new AiToolFailedException('Product not found');
        }

        return ['pricing' => $pricing];
    }
}
