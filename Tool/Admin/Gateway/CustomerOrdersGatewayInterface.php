<?php

declare(strict_types=1);

namespace CommerceAgents\Tool\Admin\Gateway;

use CommerceAgents\Agent\Tool\ToolContext;

interface CustomerOrdersGatewayInterface
{
    /**
     * @return list<array{ref: string, date: ?string, status: string, statusCode: string, totalAmount: float, currency: string, adminUrl: string}>
     */
    public function getOrdersForCustomer(int $customerId, int $limit, ToolContext $ctx): array;
}
