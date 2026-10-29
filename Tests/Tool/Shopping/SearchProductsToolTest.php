<?php

declare(strict_types=1);

namespace CommerceAgents\Tests\Tool\Shopping;

use CommerceAgents\Agent\Tool\ToolContext;
use CommerceAgents\Tests\Support\ToolTestContext;
use CommerceAgents\Tool\Shopping\Gateway\CatalogGatewayInterface;
use CommerceAgents\Tool\Shopping\Gateway\FeatureGatewayInterface;
use CommerceAgents\Tool\Shopping\Gateway\OptionGatewayInterface;
use CommerceAgents\Tool\Shopping\SearchProductsTool;
use PHPUnit\Framework\TestCase;

class FakeCatalogGateway implements CatalogGatewayInterface
{
    /** @var array<string, mixed> */
    public array $lastSearch = [];

    /** @var array<string, mixed> */
    public array $lastVariantSearch = [];

    /**
     * @param list<array{id: int, ref: string, title: string, description: string, categories: list<string>, price: ?float, promoPrice: ?float, currency: ?string, url: ?string, imageUrl: ?string, inStock: bool}>            $results
     * @param array{id: int, title: string, url: string|null, productCount: int}|null                                                                                                                                          $matchedCategory
     * @param list<array{id: int, ref: string, productId: int, productTitle: string, url: string|null, label: string, price: float|null, promoPrice: float|null, currency: string|null, inStock: bool, imageUrl: string|null}> $variants
     */
    public function __construct(
        private readonly array $results = [],
        private readonly ?array $matchedCategory = null,
        private readonly array $variants = [],
    ) {
    }

    public function searchProducts(?string $query, ?int $categoryId, ?int $featureAvId, ?float $minPrice, ?float $maxPrice, bool $promoOnly, int $limit, ToolContext $ctx): array
    {
        $this->lastSearch = [
            'query' => $query,
            'categoryId' => $categoryId,
            'featureAvId' => $featureAvId,
            'minPrice' => $minPrice,
            'maxPrice' => $maxPrice,
            'promoOnly' => $promoOnly,
            'limit' => $limit,
        ];

        return ['products' => $this->results, 'matchedCategory' => $this->matchedCategory];
    }

    public function searchVariants(?string $query, int $attributeAvId, ?int $categoryId, ?float $minPrice, ?float $maxPrice, bool $promoOnly, int $limit, ToolContext $ctx): array
    {
        $this->lastVariantSearch = [
            'query' => $query,
            'attributeAvId' => $attributeAvId,
            'categoryId' => $categoryId,
            'minPrice' => $minPrice,
            'maxPrice' => $maxPrice,
            'promoOnly' => $promoOnly,
            'limit' => $limit,
        ];

        return $this->variants;
    }

    public function getProductDetails(int $productId, ToolContext $ctx): ?array
    {
        return null;
    }

    public function getDefaultCategoryId(int $productId): ?int
    {
        return null;
    }
}

class FakeOptionGateway implements OptionGatewayInterface
{
    /**
     * @param array{id: int, title: string, attribute: string, variantCount: int}|null $value
     */
    public function __construct(private readonly ?array $value = ['id' => 3, 'title' => 'Orange', 'attribute' => 'Couleur', 'variantCount' => 11])
    {
    }

    public function getValues(string $locale, int $limit): array
    {
        return $this->value === null ? [] : [$this->value];
    }

    public function findValueByName(string $term, string $locale): ?array
    {
        return $this->value;
    }
}

class FakeFeatureGateway implements FeatureGatewayInterface
{
    /**
     * @param array{id: int, title: string, feature: string, productCount: int}|null $value
     */
    public function __construct(private readonly ?array $value = ['id' => 1, 'title' => 'Tissu', 'feature' => 'Matière', 'productCount' => 17])
    {
    }

    public function getValues(string $locale, int $limit): array
    {
        return $this->value === null ? [] : [$this->value];
    }

    public function findValueByName(string $term, string $locale): ?array
    {
        return $this->value;
    }
}

class SearchProductsToolTest extends TestCase
{
    public function testSearchDelegatesToGateway(): void
    {
        $gateway = new FakeCatalogGateway([['id' => 1, 'ref' => 'P1', 'title' => 'Chaise', 'description' => '', 'categories' => [], 'price' => null, 'promoPrice' => null, 'currency' => null, 'url' => null, 'imageUrl' => null, 'inStock' => true]]);
        $tool = new SearchProductsTool($gateway, new FakeOptionGateway(), new FakeFeatureGateway());

        $result = $tool->execute(['query' => 'chaise', 'limit' => 3], ToolTestContext::legacy());

        $this->assertSame('chaise', $gateway->lastSearch['query']);
        $this->assertSame(3, $gateway->lastSearch['limit']);
        $this->assertSame(1, $result['count']);
        $this->assertSame('Chaise', $result['products'][0]['title']);
    }

    public function testLimitDefaultsAndCaps(): void
    {
        $gateway = new FakeCatalogGateway();
        $tool = new SearchProductsTool($gateway, new FakeOptionGateway(), new FakeFeatureGateway());

        $tool->execute(['query' => 'x'], ToolTestContext::legacy());
        $this->assertSame(5, $gateway->lastSearch['limit']);

        $tool->execute(['query' => 'x', 'limit' => 50], ToolTestContext::legacy());
        $this->assertSame(10, $gateway->lastSearch['limit']);
    }

    public function testOptionalFiltersArePassed(): void
    {
        $gateway = new FakeCatalogGateway();
        $tool = new SearchProductsTool($gateway, new FakeOptionGateway(), new FakeFeatureGateway());

        $tool->execute(['query' => 'chaise', 'category_id' => 4, 'min_price' => 10.5, 'max_price' => 99.0], ToolTestContext::legacy());

        $this->assertSame(4, $gateway->lastSearch['categoryId']);
        $this->assertSame(10.5, $gateway->lastSearch['minPrice']);
        $this->assertSame(99.0, $gateway->lastSearch['maxPrice']);
    }

    public function testSchemaRequiresNothingSoDealsAndCategoriesCanBeListed(): void
    {
        $schema = (new SearchProductsTool(new FakeCatalogGateway(), new FakeOptionGateway(), new FakeFeatureGateway()))->inputSchema();

        $this->assertArrayNotHasKey('required', $schema);
        $this->assertFalse($schema['additionalProperties']);
        $this->assertSame('string', $schema['properties']['query']['type']);
        $this->assertSame('boolean', $schema['properties']['promo']['type']);
        $this->assertArrayHasKey('category_id', $schema['properties']);
        $this->assertArrayHasKey('min_price', $schema['properties']);
        $this->assertArrayHasKey('max_price', $schema['properties']);
        $this->assertArrayHasKey('limit', $schema['properties']);
    }

    public function testPromoOnlySearchNeedsNoQuery(): void
    {
        $gateway = new FakeCatalogGateway();
        $tool = new SearchProductsTool($gateway, new FakeOptionGateway(), new FakeFeatureGateway());

        $tool->execute(['promo' => true], ToolTestContext::legacy());

        $this->assertNull($gateway->lastSearch['query']);
        $this->assertTrue($gateway->lastSearch['promoOnly']);
    }

    public function testPromoDefaultsToFalse(): void
    {
        $gateway = new FakeCatalogGateway();
        $tool = new SearchProductsTool($gateway, new FakeOptionGateway(), new FakeFeatureGateway());

        $tool->execute(['query' => 'stacy'], ToolTestContext::legacy());

        $this->assertFalse($gateway->lastSearch['promoOnly']);
    }

    public function testCategoryFallbackIsReportedToTheAgent(): void
    {
        $gateway = new FakeCatalogGateway(
            [['id' => 14, 'ref' => 'P14', 'title' => 'Sally', 'description' => '', 'categories' => [], 'price' => null, 'promoPrice' => null, 'currency' => null, 'url' => null, 'imageUrl' => null, 'inStock' => true]],
            ['id' => 3, 'title' => 'Chairs', 'url' => 'https://shop.example/chairs.html', 'productCount' => 14],
        );

        $result = (new SearchProductsTool($gateway, new FakeOptionGateway(), new FakeFeatureGateway()))->execute(['query' => 'chairs'], ToolTestContext::legacy());

        $this->assertSame('Chairs', $result['matched_category']['title']);
        $this->assertSame(1, $result['count']);
    }

    public function testNoFallbackIsReportedOnADirectHit(): void
    {
        $result = (new SearchProductsTool(new FakeCatalogGateway([['id' => 3, 'ref' => 'P3', 'title' => 'Stacy', 'description' => '', 'categories' => [], 'price' => null, 'promoPrice' => null, 'currency' => null, 'url' => null, 'imageUrl' => null, 'inStock' => true]]), new FakeOptionGateway(), new FakeFeatureGateway()))
            ->execute(['query' => 'stacy'], ToolTestContext::legacy());

        $this->assertNull($result['matched_category']);
    }

    public function testAnOptionSearchReturnsVariantsRatherThanProducts(): void
    {
        $gateway = new FakeCatalogGateway([], null, [
            ['id' => 12, 'ref' => 'PROD003-2', 'productId' => 3, 'productTitle' => 'Stacy', 'url' => null, 'label' => 'Couleur: Orange', 'price' => null, 'promoPrice' => null, 'currency' => null, 'inStock' => true, 'imageUrl' => null],
        ]);

        $result = (new SearchProductsTool($gateway, new FakeOptionGateway(), new FakeFeatureGateway()))
            ->execute(['option' => 'orange'], ToolTestContext::legacy());

        $this->assertSame(1, $result['count']);
        $this->assertSame('PROD003-2', $result['variants'][0]['ref']);
        $this->assertSame('Orange', $result['matched_option']['title']);
        $this->assertArrayNotHasKey('products', $result);
        $this->assertSame(3, $gateway->lastVariantSearch['attributeAvId']);
    }

    public function testAnOptionSearchKeepsTheOtherFilters(): void
    {
        $gateway = new FakeCatalogGateway();

        (new SearchProductsTool($gateway, new FakeOptionGateway(), new FakeFeatureGateway()))->execute(
            ['option' => 'orange', 'query' => 'stacy', 'category_id' => 5, 'max_price' => 300, 'promo' => true, 'limit' => 4],
            ToolTestContext::legacy(),
        );

        $this->assertSame('stacy', $gateway->lastVariantSearch['query']);
        $this->assertSame(5, $gateway->lastVariantSearch['categoryId']);
        $this->assertSame(300.0, $gateway->lastVariantSearch['maxPrice']);
        $this->assertTrue($gateway->lastVariantSearch['promoOnly']);
        $this->assertSame(4, $gateway->lastVariantSearch['limit']);
    }

    public function testAnUnknownOptionSaysSoRatherThanSearchingEverything(): void
    {
        $gateway = new FakeCatalogGateway();

        $result = (new SearchProductsTool($gateway, new FakeOptionGateway(null), new FakeFeatureGateway()))
            ->execute(['option' => 'fluo'], ToolTestContext::legacy());

        $this->assertSame(0, $result['count']);
        $this->assertSame([], $result['variants']);
        $this->assertSame('fluo', $result['unknown_option']);
        $this->assertSame([], $gateway->lastVariantSearch);
    }

    public function testABlankOptionFallsBackToAProductSearch(): void
    {
        $gateway = new FakeCatalogGateway([['id' => 3, 'ref' => 'P3', 'title' => 'Stacy', 'description' => '', 'categories' => [], 'price' => null, 'promoPrice' => null, 'currency' => null, 'url' => null, 'imageUrl' => null, 'inStock' => true]]);

        $result = (new SearchProductsTool($gateway, new FakeOptionGateway(), new FakeFeatureGateway()))
            ->execute(['option' => '   ', 'query' => 'stacy'], ToolTestContext::legacy());

        $this->assertArrayHasKey('products', $result);
        $this->assertSame('stacy', $gateway->lastSearch['query']);
    }

    public function testAMaterialGoesThroughTheFeatureFilter(): void
    {
        $gateway = new FakeCatalogGateway([['id' => 3, 'ref' => 'P3', 'title' => 'Stacy', 'description' => '', 'categories' => [], 'price' => null, 'promoPrice' => null, 'currency' => null, 'url' => null, 'imageUrl' => null, 'inStock' => true]]);

        $result = (new SearchProductsTool($gateway, new FakeOptionGateway(), new FakeFeatureGateway()))
            ->execute(['feature' => 'tissu'], ToolTestContext::legacy());

        $this->assertSame(1, $gateway->lastSearch['featureAvId']);
        $this->assertSame('Tissu', $result['matched_feature']['title']);
        $this->assertSame('Matière', $result['matched_feature']['feature']);
    }

    public function testAnUnknownFeatureSaysSoRatherThanGuessingACategory(): void
    {
        $gateway = new FakeCatalogGateway([['id' => 3, 'ref' => 'P3', 'title' => 'Stacy', 'description' => '', 'categories' => [], 'price' => null, 'promoPrice' => null, 'currency' => null, 'url' => null, 'imageUrl' => null, 'inStock' => true]]);

        $result = (new SearchProductsTool($gateway, new FakeOptionGateway(), new FakeFeatureGateway(null)))
            ->execute(['feature' => 'velours martien'], ToolTestContext::legacy());

        $this->assertSame(0, $result['count']);
        $this->assertSame([], $result['products']);
        $this->assertSame('velours martien', $result['unknown_feature']);
        $this->assertSame([], $gateway->lastSearch);
    }

    public function testASearchWithoutFeatureLeavesTheFilterOut(): void
    {
        $gateway = new FakeCatalogGateway();

        (new SearchProductsTool($gateway, new FakeOptionGateway(), new FakeFeatureGateway()))
            ->execute(['query' => 'stacy'], ToolTestContext::legacy());

        $this->assertNull($gateway->lastSearch['featureAvId']);
    }

    public function testAFeatureCombinesWithACategory(): void
    {
        $gateway = new FakeCatalogGateway();

        (new SearchProductsTool($gateway, new FakeOptionGateway(), new FakeFeatureGateway()))
            ->execute(['feature' => 'tissu', 'category_id' => 6], ToolTestContext::legacy());

        $this->assertSame(1, $gateway->lastSearch['featureAvId']);
        $this->assertSame(6, $gateway->lastSearch['categoryId']);
    }
}
