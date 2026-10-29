<?php

declare(strict_types=1);

namespace CommerceAgents\Tests\Tool\Shopping;

use CommerceAgents\Agent\Tool\ToolContext;
use CommerceAgents\Tests\Support\ToolTestContext;
use CommerceAgents\Tool\Shopping\Gateway\CatalogGatewayInterface;
use CommerceAgents\Tool\Shopping\GetProductDetailsTool;
use PHPUnit\Framework\TestCase;
use Thelia\Domain\Ai\Tool\Exception\AiToolFailedException;

class FakeDetailsCatalogGateway implements CatalogGatewayInterface
{
    public ?int $lastProductId = null;

    /**
     * @param array{id: int, ref: string, title: string, description: string, categories: list<string>, price: ?float, promoPrice: ?float, currency: ?string, url: ?string, imageUrl: ?string, inStock: bool, pses: list<array{id: int, ref: string, isDefault: bool, attributes: array<string, string>, label: string, price: ?float, promoPrice: ?float, stock: float, inStock: bool, imageUrl: ?string}>}|null $details
     */
    public function __construct(private readonly ?array $details = null)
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
        $this->lastProductId = $productId;

        return $this->details;
    }

    public function getDefaultCategoryId(int $productId): ?int
    {
        return null;
    }
}

class GetProductDetailsToolTest extends TestCase
{
    public function testReturnsProductFromGateway(): void
    {
        $gateway = new FakeDetailsCatalogGateway(['id' => 7, 'ref' => 'PROD7', 'title' => 'Chaise', 'description' => '', 'categories' => [], 'price' => null, 'promoPrice' => null, 'currency' => null, 'url' => null, 'imageUrl' => null, 'inStock' => true, 'pses' => []]);
        $tool = new GetProductDetailsTool($gateway);

        $result = $tool->execute(['product_id' => 7], ToolTestContext::legacy());

        $this->assertSame(7, $gateway->lastProductId);
        $this->assertSame('Chaise', $result['product']['title']);
    }

    public function testUnknownProductReturnsErrorNotException(): void
    {
        $tool = new GetProductDetailsTool(new FakeDetailsCatalogGateway(null));

        $this->expectException(AiToolFailedException::class);

        $tool->execute(['product_id' => 999], ToolTestContext::legacy());
    }

    public function testSchemaRequiresProductId(): void
    {
        $schema = (new GetProductDetailsTool(new FakeDetailsCatalogGateway()))->inputSchema();

        $this->assertSame(['product_id'], $schema['required']);
        $this->assertSame('integer', $schema['properties']['product_id']['type']);
    }
}
