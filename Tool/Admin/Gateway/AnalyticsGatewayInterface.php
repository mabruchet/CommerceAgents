<?php

declare(strict_types=1);

namespace CommerceAgents\Tool\Admin\Gateway;

use CommerceAgents\Agent\Tool\ToolContext;

interface AnalyticsGatewayInterface
{
    /**
     * @return array{periodDays: int, revenue: float, orderCount: int, currency: string,
     *               topProducts: list<array{ref: string, title: string, unitsSold: int|float, revenue: float}>,
     *               statusBreakdown: list<array{status: string, count: int}>}
     */
    public function getSalesAnalytics(int $periodDays, ToolContext $ctx): array;
}
