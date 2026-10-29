<?php

declare(strict_types=1);

namespace CommerceAgents\Tests\Support;

use CommerceAgents\Agent\Tool\ToolContext;
use CommerceAgents\Tool\Shopping\Gateway\CartGatewayInterface;

class FakeCartGateway implements CartGatewayInterface
{
    /** @var array{productId: int, productSaleElementsId: ?int, quantity: int} */
    public array $lastAdd = ['productId' => 0, 'productSaleElementsId' => null, 'quantity' => 0];
    public int $getCartCalls = 0;

    /**
     * @param array{items: list<array{productId: int, title: string, quantity: int, unitTaxedPrice: float, totalTaxedPrice: float, imageUrl?: ?string}>, totalTaxedAmount: float, currency: ?string, itemCount: int} $cartState
     */
    public function __construct(private readonly array $cartState = ['items' => [], 'totalTaxedAmount' => 0.0, 'currency' => 'EUR', 'itemCount' => 0])
    {
    }

    public function addToCart(int $productId, ?int $productSaleElementsId, int $quantity, ToolContext $ctx): array
    {
        $this->lastAdd = [
            'productId' => $productId,
            'productSaleElementsId' => $productSaleElementsId,
            'quantity' => $quantity,
        ];

        return $this->cartState;
    }

    public function getCart(ToolContext $ctx): array
    {
        ++$this->getCartCalls;

        return $this->cartState;
    }
}
