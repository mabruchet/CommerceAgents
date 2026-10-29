<?php

declare(strict_types=1);

namespace CommerceAgents\Tests\Tool\Admin;

use CommerceAgents\Agent\Tool\ToolContext;
use CommerceAgents\Tests\Support\ToolTestContext;
use CommerceAgents\Tool\Admin\Gateway\CatalogAdminGatewayInterface;
use CommerceAgents\Tool\Admin\GetInventoryTool;
use CommerceAgents\Tool\Admin\GetListingsTool;
use CommerceAgents\Tool\Admin\GetPricingTool;
use PHPUnit\Framework\TestCase;
use Thelia\Domain\Ai\Tool\AiToolContext;
use Thelia\Domain\Ai\Tool\Exception\AiToolFailedException;

class FakeCatalogAdminGateway implements CatalogAdminGatewayInterface
{
    /** @var array<string, mixed> */
    public array $lastCall = [];

    /**
     * @param list<array{id: int, ref: string, title: string, visible: bool, position: int, categoryTitles: list<string>, publicUrl: ?string, imageUrl: ?string}>                   $listings
     * @param list<array{productId: int, productRef: string, pseId: int, pseRef: string, title: string, quantity: float, isDefault: bool, imageUrl: ?string}>                       $inventory
     * @param array{productId: int, ref: string, title: string, pses: list<array{pseId: int, ref: string, price: ?float, promoPrice: ?float, promo: bool, currency: ?string}>}|null $pricing
     */
    public function __construct(
        private readonly array $listings = [],
        private readonly array $inventory = [],
        private readonly ?array $pricing = null,
    ) {
    }

    public function getListings(?string $search, int $limit, int $offset, ToolContext $ctx): array
    {
        $this->lastCall = ['search' => $search, 'limit' => $limit, 'offset' => $offset];

        return $this->listings;
    }

    public function getInventory(?float $lowStockThreshold, int $limit, ToolContext $ctx): array
    {
        $this->lastCall = ['lowStockThreshold' => $lowStockThreshold, 'limit' => $limit];

        return $this->inventory;
    }

    public function getPricing(int $productId, ToolContext $ctx): ?array
    {
        $this->lastCall = ['productId' => $productId];

        return $this->pricing;
    }
}

class CatalogAdminToolsTest extends TestCase
{
    private function adminContext(): AiToolContext
    {
        return ToolTestContext::legacy(isAdmin: true, adminId: 1);
    }

    public function testListingsDefaultsAndCaps(): void
    {
        $gateway = new FakeCatalogAdminGateway(listings: [['id' => 1, 'ref' => 'REF1', 'title' => 'Chaise', 'visible' => true, 'position' => 1, 'categoryTitles' => [], 'publicUrl' => null, 'imageUrl' => null]]);
        $tool = new GetListingsTool($gateway);

        $result = $tool->execute([], $this->adminContext());
        $this->assertSame(10, $gateway->lastCall['limit']);
        $this->assertSame(0, $gateway->lastCall['offset']);
        $this->assertNull($gateway->lastCall['search']);
        $this->assertSame(1, $result['count']);

        $tool->execute(['limit' => 500, 'search' => 'chaise', 'offset' => 20], $this->adminContext());
        $this->assertSame(50, $gateway->lastCall['limit']);
        $this->assertSame('chaise', $gateway->lastCall['search']);
        $this->assertSame(20, $gateway->lastCall['offset']);
    }

    public function testInventoryThresholdAndLimit(): void
    {
        $gateway = new FakeCatalogAdminGateway(inventory: [['productId' => 3, 'productRef' => 'PROD3', 'pseId' => 4, 'pseRef' => 'PSE4', 'title' => 'Chaise', 'quantity' => 0.0, 'isDefault' => true, 'imageUrl' => null]]);
        $tool = new GetInventoryTool($gateway);

        $result = $tool->execute([], $this->adminContext());
        $this->assertNull($gateway->lastCall['lowStockThreshold']);
        $this->assertSame(20, $gateway->lastCall['limit']);
        $this->assertSame(0.0, $result['inventory'][0]['quantity']);

        $tool->execute(['low_stock_threshold' => 5, 'limit' => 500], $this->adminContext());
        $this->assertSame(5.0, $gateway->lastCall['lowStockThreshold']);
        $this->assertSame(100, $gateway->lastCall['limit']);
    }

    public function testPricingRequiresProductIdAndHandlesUnknown(): void
    {
        $tool = new GetPricingTool(new FakeCatalogAdminGateway(pricing: null));

        $this->assertSame(['product_id'], $tool->inputSchema()['required']);

        $this->expectException(AiToolFailedException::class);
        $this->expectExceptionMessage('Product not found');

        $tool->execute(['product_id' => 999], $this->adminContext());
    }

    public function testPricingReturnsGatewayPayload(): void
    {
        $gateway = new FakeCatalogAdminGateway(pricing: ['productId' => 3, 'ref' => 'PROD3', 'title' => 'Chaise', 'pses' => []]);
        $tool = new GetPricingTool($gateway);

        $result = $tool->execute(['product_id' => 3], $this->adminContext());

        $this->assertSame(3, $gateway->lastCall['productId']);
        $this->assertSame(3, $result['pricing']['productId']);
    }
}
