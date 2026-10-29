<?php

declare(strict_types=1);

namespace CommerceAgents\Tool\Shopping\Gateway;

use CommerceAgents\Agent\Tool\ToolContext;

interface OrderGatewayInterface
{
    /**
     * @return list<array{ref: string, date: ?string, status: string, statusCode: string, totalAmount: float, currency: string, url: string}>
     */
    public function getOrders(int $customerId, int $limit, ToolContext $ctx): array;
}
