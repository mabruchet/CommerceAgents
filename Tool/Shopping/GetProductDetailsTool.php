<?php

declare(strict_types=1);

namespace CommerceAgents\Tool\Shopping;

use CommerceAgents\Agent\Tool\ToolContext;
use CommerceAgents\Tool\Shopping\Gateway\CatalogGatewayInterface;
use Thelia\Domain\Ai\AiAudience;
use Thelia\Domain\Ai\Tool\AiReadToolInterface;
use Thelia\Domain\Ai\Tool\AiToolContext;
use Thelia\Domain\Ai\Tool\AsAiTool;
use Thelia\Domain\Ai\Tool\Exception\AiToolFailedException;

#[AsAiTool(
    name: 'commerceagents_get_product_details',
    description: 'Get the full detail of one product: description, and every variant under "pses" '
            .'with its own label, picture, stock and taxed price in the customer currency. '
            .'Call it whenever the visitor asks about an option of a product — colours, sizes, '
            .'materials, what is left in stock — rather than answering from a search result.',
    audiences: [AiAudience::Public, AiAudience::Customer],
)]
final readonly class GetProductDetailsTool implements AiReadToolInterface
{
    public function __construct(
        private CatalogGatewayInterface $catalogGateway,
    ) {
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => [
                'product_id' => ['type' => 'integer', 'description' => 'Product id as returned by commerceagents_search_products'],
            ],
            'required' => ['product_id'],
        ];
    }

    public function execute(array $arguments, AiToolContext $context): array
    {
        $toolContext = ToolContext::fromAiContext($context);

        $product = $this->catalogGateway->getProductDetails((int) $arguments['product_id'], $toolContext);

        if ($product === null) {
            throw new AiToolFailedException('Product not found');
        }

        return ['product' => $product];
    }
}
