<?php

declare(strict_types=1);

namespace CommerceAgents\Tests\Support;

use CommerceAgents\Agent\Tool\ToolContext;
use CommerceAgents\Tool\Shopping\Gateway\OrderGatewayInterface;

class FakeOrderGateway implements OrderGatewayInterface
{
    /** @var array<string, mixed> */
    public array $lastCall = [];

    /**
     * @param list<array{ref: string, date: ?string, status: string, statusCode: string, totalAmount: float, currency: string, url: string}> $orders
     */
    public function __construct(private readonly array $orders = [])
    {
    }

    public function getOrders(int $customerId, int $limit, ToolContext $ctx): array
    {
        $this->lastCall = ['customerId' => $customerId, 'limit' => $limit];

        return $this->orders;
    }
}
