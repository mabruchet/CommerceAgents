<?php

declare(strict_types=1);

namespace CommerceAgents\Tests\Support;

use CommerceAgents\Agent\Tool\ToolContext;
use CommerceAgents\Tool\Admin\Gateway\SalesVelocityGatewayInterface;

class FakeSalesVelocityGateway implements SalesVelocityGatewayInterface
{
    /** @var list<int|string> */
    public array $lastCall = [];

    /**
     * @param array{pseId: int, pseRef: string, productId: int, productRef: string, quantity: float, weeks: int, unitsSold: float, velocityPerWeek: float, windowStart: string, windowEnd: string}|array{error: string} $result
     */
    public function __construct(private readonly array $result = [
        'pseId' => 12,
        'pseRef' => 'BUR-OSLO-01',
        'productId' => 6,
        'productRef' => 'PROD006',
        'quantity' => 4.0,
        'weeks' => 4,
        'unitsSold' => 24.0,
        'velocityPerWeek' => 6.0,
        'windowStart' => '2026-08-24',
        'windowEnd' => '2026-09-21',
    ])
    {
    }

    public function getSalesVelocity(int $pseId, int $weeks, ToolContext $ctx): array
    {
        $this->lastCall = ['getSalesVelocity', $pseId, $weeks];

        return $this->result;
    }
}
