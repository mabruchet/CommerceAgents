<?php

declare(strict_types=1);

namespace CommerceAgents\Tests\Service\Proactive;

use CommerceAgents\Agent\Proactive\ProactiveSignal;
use CommerceAgents\Agent\Tool\ToolContext;
use CommerceAgents\Service\Proactive\LowStockScenarioResolver;
use CommerceAgents\Tests\Support\ModuleCatalogues;
use CommerceAgents\Tool\Shopping\Gateway\CartGatewayInterface;
use CommerceAgents\Tool\Shopping\Gateway\CatalogGatewayInterface;
use PHPUnit\Framework\TestCase;

final class FakeLowStockCatalogGateway implements CatalogGatewayInterface
{
    /**
     * @param array<string, mixed>|null $product
     */
    public function __construct(private readonly ?array $product = null)
    {
    }

    public function searchProducts(?string $query, ?int $categoryId, ?int $featureAvId, ?float $minPrice, ?float $maxPrice, bool $promoOnly, int $limit, ToolContext $ctx): array
    {
        return ['products' => [], 'matchedCategory' => null];
    }

    public function searchVariants(?string $query, int $attributeAvId, ?int $categoryId, ?float $minPrice, ?float $maxPrice, bool $promoOnly, int $limit, ToolContext $ctx): array
    {
        return [];
    }

    public function getProductDetails(int $productId, ToolContext $ctx): ?array
    {
        return $this->product;
    }

    public function getDefaultCategoryId(int $productId): ?int
    {
        return null;
    }
}

final class FakeLowStockCartGateway implements CartGatewayInterface
{
    /**
     * @param list<int> $productIdsInCart
     */
    public function __construct(private readonly array $productIdsInCart = [])
    {
    }

    public function addToCart(int $productId, ?int $productSaleElementsId, int $quantity, ToolContext $ctx): array
    {
        return $this->getCart($ctx);
    }

    public function getCart(ToolContext $ctx): array
    {
        return [
            'items' => array_map(static fn (int $id): array => ['productId' => $id, 'title' => 'Product '.$id, 'quantity' => 1, 'unitTaxedPrice' => 10.0, 'totalTaxedPrice' => 10.0], $this->productIdsInCart),
            'totalTaxedAmount' => 0.0,
            'currency' => null,
            'itemCount' => \count($this->productIdsInCart),
        ];
    }
}

final class LowStockScenarioResolverTest extends TestCase
{
    use ModuleCatalogues;

    /**
     * @param array<string, mixed>|null $product
     * @param list<int>                 $productIdsInCart
     */
    private function resolver(?array $product, array $productIdsInCart = []): LowStockScenarioResolver
    {
        return new LowStockScenarioResolver(new FakeLowStockCatalogGateway($product), new FakeLowStockCartGateway($productIdsInCart), 5, $this->moduleTranslator());
    }

    /**
     * @param list<array<string, mixed>> $pses
     *
     * @return array<string, mixed>
     */
    private function productWithPses(array $pses): array
    {
        return ['id' => 42, 'title' => 'Fauteuil Oslo', 'url' => 'https://shop.example/oslo', 'imageUrl' => 'https://shop.example/oslo.jpg', 'pses' => $pses];
    }

    public function testIgnoresASignalOfAnotherType(): void
    {
        $resolver = $this->resolver(null);

        $result = $resolver->resolve(new ProactiveSignal('cart_idle'), new ToolContext());

        $this->assertNull($result);
    }

    public function testWarnsWithTheRealStockCountBelowThreshold(): void
    {
        $product = $this->productWithPses([['id' => 1, 'stock' => 3]]);
        $resolver = $this->resolver($product);

        $result = $resolver->resolve(
            new ProactiveSignal(LowStockScenarioResolver::SIGNAL_TYPE, ['product_id' => 42]),
            new ToolContext(locale: 'fr_FR'),
        );

        $this->assertNotNull($result);
        $this->assertSame(42, $result->productId);
        $this->assertStringContainsString('3', $result->message);
        $this->assertSame('Il en reste 3 en stock pour Fauteuil Oslo.', $result->message);
        $this->assertSame('En stock : 3', $result->productStockLabel);
    }

    public function testNoMessageWhenStockIsAtOrAboveTheThreshold(): void
    {
        $product = $this->productWithPses([['id' => 1, 'stock' => 5]]);
        $resolver = $this->resolver($product);

        $result = $resolver->resolve(
            new ProactiveSignal(LowStockScenarioResolver::SIGNAL_TYPE, ['product_id' => 42]),
            new ToolContext(),
        );

        $this->assertNull($result);
    }

    public function testNoMessageWhenTheProductIsAlreadyInTheCart(): void
    {
        $product = $this->productWithPses([['id' => 1, 'stock' => 2]]);
        $resolver = $this->resolver($product, [42]);

        $result = $resolver->resolve(
            new ProactiveSignal(LowStockScenarioResolver::SIGNAL_TYPE, ['product_id' => 42]),
            new ToolContext(),
        );

        $this->assertNull($result);
    }

    public function testNeverReadsTheStockOfASingleVariantAsTheStockOfTheProduct(): void
    {
        $product = $this->productWithPses([
            ['id' => 1, 'stock' => 20],
            ['id' => 2, 'stock' => 1],
        ]);
        $resolver = $this->resolver($product);

        $result = $resolver->resolve(
            new ProactiveSignal(LowStockScenarioResolver::SIGNAL_TYPE, ['product_id' => 42, 'pse_id' => 2]),
            new ToolContext(),
        );

        $this->assertNull($result, 'one variant nearly gone while the product has 21 left is not a scarcity');
    }

    public function testAddsUpTheStockOfAllVariants(): void
    {
        $product = $this->productWithPses([
            ['id' => 1, 'stock' => 2],
            ['id' => 2, 'stock' => 1],
            ['id' => 3, 'stock' => 0],
        ]);

        $result = $this->resolver($product)->resolve(
            new ProactiveSignal(LowStockScenarioResolver::SIGNAL_TYPE, ['product_id' => 42]),
            new ToolContext(locale: 'en_US'),
        );

        $this->assertSame('There are 3 left in stock for Fauteuil Oslo.', $result?->message);
    }

    public function testNoMessageWhenEveryVariantIsOutOfStock(): void
    {
        $result = $this->resolver($this->productWithPses([['id' => 1, 'stock' => 0]]))->resolve(
            new ProactiveSignal(LowStockScenarioResolver::SIGNAL_TYPE, ['product_id' => 42]),
            new ToolContext(),
        );

        $this->assertNull($result);
    }

    public function testNoMessageWhenTheProductNoLongerExists(): void
    {
        $resolver = $this->resolver(null);

        $result = $resolver->resolve(
            new ProactiveSignal(LowStockScenarioResolver::SIGNAL_TYPE, ['product_id' => 42]),
            new ToolContext(),
        );

        $this->assertNull($result);
    }
}
