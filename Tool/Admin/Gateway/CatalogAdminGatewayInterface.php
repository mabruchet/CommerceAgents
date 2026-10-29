<?php

declare(strict_types=1);

namespace CommerceAgents\Tool\Admin\Gateway;

use CommerceAgents\Agent\Tool\ToolContext;

interface CatalogAdminGatewayInterface
{
    /**
     * @return list<array{id: int, ref: string, title: string, visible: bool, position: int,
     *               categoryTitles: list<string>, publicUrl: ?string, imageUrl: ?string}>
     */
    public function getListings(?string $search, int $limit, int $offset, ToolContext $ctx): array;

    /**
     * @return list<array{productId: int, productRef: string, pseId: int, pseRef: string, title: string,
     *               quantity: float, isDefault: bool, imageUrl: ?string}> sorted by ascending stock
     */
    public function getInventory(?float $lowStockThreshold, int $limit, ToolContext $ctx): array;

    /**
     * @return array{productId: int, ref: string, title: string,
     *               pses: list<array{pseId: int, ref: string, price: ?float, promoPrice: ?float, promo: bool, currency: ?string}>}|null catalog pre-tax prices
     */
    public function getPricing(int $productId, ToolContext $ctx): ?array;
}
