<?php

declare(strict_types=1);

namespace CommerceAgents\Tool\Shopping\Gateway;

use CommerceAgents\Agent\Tool\ToolContext;

interface CartGatewayInterface
{
    /**
     * @return array{items: list<array{productId: int, title: string, quantity: int, unitTaxedPrice: float, totalTaxedPrice: float, imageUrl?: ?string}>,
     *               totalTaxedAmount: float, currency: ?string, itemCount: int} cart state after the addition
     */
    public function addToCart(int $productId, ?int $productSaleElementsId, int $quantity, ToolContext $ctx): array;

    /**
     * @return array{items: list<array{productId: int, title: string, quantity: int, unitTaxedPrice: float, totalTaxedPrice: float, imageUrl?: ?string}>,
     *               totalTaxedAmount: float, currency: ?string, itemCount: int}
     */
    public function getCart(ToolContext $ctx): array;
}
