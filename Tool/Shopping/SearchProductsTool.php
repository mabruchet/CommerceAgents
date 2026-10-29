<?php

declare(strict_types=1);

namespace CommerceAgents\Tool\Shopping;

use CommerceAgents\Agent\Tool\ToolContext;
use CommerceAgents\Tool\Shopping\Gateway\CatalogGatewayInterface;
use CommerceAgents\Tool\Shopping\Gateway\FeatureGatewayInterface;
use CommerceAgents\Tool\Shopping\Gateway\OptionGatewayInterface;
use Thelia\Domain\Ai\AiAudience;
use Thelia\Domain\Ai\Tool\AiReadToolInterface;
use Thelia\Domain\Ai\Tool\AiToolContext;
use Thelia\Domain\Ai\Tool\AsAiTool;

#[AsAiTool(
    name: 'commerceagents_search_products',
    description: 'Search the store catalog. Returns matching products with their taxed price in the '
            .'customer currency, categories, public URL and image; promo_price is only present on '
            .'products that are actually discounted. Product titles are usually model names, not '
            .'product types, so a type word ("chair", "sofa") is matched against category names: '
            .'when that happens the answer carries matched_category. Combine filters freely — call '
            .'it with promo=true and no query to list current deals, or with category_id alone to '
            .'browse a category. min_price is a floor and max_price is a ceiling: "under 200" is '
            .'max_price=200 with no min_price. Price filters apply to pre-tax prices. '
            .'A colour, a size or any other option lives on the variants, never in a title: pass it '
            .'as option ("orange", "taille M") and the answer lists the matching variants under '
            .'"variants" instead of whole products, each with its own reference and price. '
            .'A material, a style or any property of the product itself is a feature, not a category: '
            .'pass it as feature ("tissu", "bois") rather than guessing a category_id.',
    audiences: [AiAudience::Public],
)]
final readonly class SearchProductsTool implements AiReadToolInterface
{
    private const DEFAULT_LIMIT = 5;
    private const MAX_LIMIT = 10;

    public function __construct(
        private CatalogGatewayInterface $catalogGateway,
        private OptionGatewayInterface $optionGateway,
        private FeatureGatewayInterface $featureGateway,
    ) {
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => [
                'query' => ['type' => 'string', 'description' => 'Keywords matched against product titles, then against category names'],
                'category_id' => ['type' => 'integer', 'description' => 'Restrict to one category, as returned by commerceagents_get_categories'],
                'option' => ['type' => 'string', 'description' => 'An option value such as a colour or a size. Returns the variants carrying it, not whole products.'],
                'feature' => ['type' => 'string', 'description' => 'A feature value of the product itself, such as a material ("tissu", "bois", "cuir") or a style.'],
                'promo' => ['type' => 'boolean', 'description' => 'Only products currently on sale'],
                'min_price' => ['type' => 'number', 'description' => 'Cheapest acceptable pre-tax price. Use it for "at least", "more than", "from X". Leave it out for "under X".'],
                'max_price' => ['type' => 'number', 'description' => 'Dearest acceptable pre-tax price. Use it for "under", "less than", "up to", "cheap", "budget". Leave it out for "over X".'],
                'limit' => ['type' => 'integer', 'description' => 'Max results (default 5, max 10)'],
            ],
        ];
    }

    public function execute(array $arguments, AiToolContext $context): array
    {
        $toolContext = ToolContext::fromAiContext($context);

        $limit = min(max(1, (int) ($arguments['limit'] ?? self::DEFAULT_LIMIT)), self::MAX_LIMIT);
        $option = trim((string) ($arguments['option'] ?? ''));

        if ($option !== '') {
            return $this->searchByOption($option, $arguments, $limit, $toolContext);
        }

        $feature = trim((string) ($arguments['feature'] ?? ''));
        $matchedFeature = null;
        if ($feature !== '') {
            $matchedFeature = $this->featureGateway->findValueByName($feature, $toolContext->locale);
            if ($matchedFeature === null) {
                // Saying so beats falling back on whatever category looks close.
                return ['count' => 0, 'products' => [], 'matched_category' => null, 'unknown_feature' => $feature];
            }
        }

        $search = $this->catalogGateway->searchProducts(
            query: isset($arguments['query']) ? (string) $arguments['query'] : null,
            categoryId: isset($arguments['category_id']) ? (int) $arguments['category_id'] : null,
            featureAvId: $matchedFeature['id'] ?? null,
            minPrice: isset($arguments['min_price']) ? (float) $arguments['min_price'] : null,
            maxPrice: isset($arguments['max_price']) ? (float) $arguments['max_price'] : null,
            promoOnly: (bool) ($arguments['promo'] ?? false),
            limit: $limit,
            ctx: $toolContext,
        );

        return [
            'count' => \count($search['products']),
            'products' => $search['products'],
            'matched_category' => $search['matchedCategory'],
            'matched_feature' => $matchedFeature,
        ];
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @return array<string, mixed>
     */
    private function searchByOption(string $option, array $arguments, int $limit, ToolContext $toolContext): array
    {
        $value = $this->optionGateway->findValueByName($option, $toolContext->locale);

        if ($value === null) {
            return ['count' => 0, 'variants' => [], 'matched_option' => null, 'unknown_option' => $option];
        }

        $variants = $this->catalogGateway->searchVariants(
            query: isset($arguments['query']) ? (string) $arguments['query'] : null,
            attributeAvId: $value['id'],
            categoryId: isset($arguments['category_id']) ? (int) $arguments['category_id'] : null,
            minPrice: isset($arguments['min_price']) ? (float) $arguments['min_price'] : null,
            maxPrice: isset($arguments['max_price']) ? (float) $arguments['max_price'] : null,
            promoOnly: (bool) ($arguments['promo'] ?? false),
            limit: $limit,
            ctx: $toolContext,
        );

        return ['count' => \count($variants), 'variants' => $variants, 'matched_option' => $value];
    }
}
