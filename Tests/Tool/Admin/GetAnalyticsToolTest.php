<?php

declare(strict_types=1);

namespace CommerceAgents\Tests\Tool\Admin;

use CommerceAgents\Agent\Tool\ToolContext;
use CommerceAgents\Tests\Support\ToolTestContext;
use CommerceAgents\Tool\Admin\Gateway\AnalyticsGatewayInterface;
use CommerceAgents\Tool\Admin\GetAnalyticsTool;
use PHPUnit\Framework\TestCase;
use Thelia\Domain\Ai\Tool\AiToolContext;

class FakeAnalyticsGateway implements AnalyticsGatewayInterface
{
    /** @var array<string, mixed> */
    public array $lastCall = [];

    /**
     * @param array{periodDays: int, revenue: float, orderCount: int, currency: string, topProducts: list<array{ref: string, title: string, unitsSold: int|float, revenue: float}>, statusBreakdown: list<array{status: string, count: int}>} $analytics
     */
    public function __construct(private readonly array $analytics = ['periodDays' => 30, 'revenue' => 0.0, 'orderCount' => 0, 'currency' => 'EUR', 'topProducts' => [], 'statusBreakdown' => []])
    {
    }

    public function getSalesAnalytics(int $periodDays, ToolContext $ctx): array
    {
        $this->lastCall = ['periodDays' => $periodDays];

        return $this->analytics;
    }
}

class GetAnalyticsToolTest extends TestCase
{
    private function adminContext(): AiToolContext
    {
        return ToolTestContext::legacy(isAdmin: true, adminId: 1);
    }

    public function testPeriodDefaultsAndBounds(): void
    {
        $gateway = new FakeAnalyticsGateway();
        $tool = new GetAnalyticsTool($gateway);

        $tool->execute([], $this->adminContext());
        $this->assertSame(30, $gateway->lastCall['periodDays']);

        $tool->execute(['period_days' => 1000], $this->adminContext());
        $this->assertSame(365, $gateway->lastCall['periodDays']);

        $tool->execute(['period_days' => 0], $this->adminContext());
        $this->assertSame(1, $gateway->lastCall['periodDays']);
    }

    public function testDelegatesToGateway(): void
    {
        $gateway = new FakeAnalyticsGateway(['periodDays' => 7, 'revenue' => 1234.5, 'orderCount' => 12, 'currency' => 'EUR', 'topProducts' => [], 'statusBreakdown' => []]);
        $tool = new GetAnalyticsTool($gateway);

        $result = $tool->execute(['period_days' => 7], $this->adminContext());

        $this->assertSame(7, $gateway->lastCall['periodDays']);
        $this->assertSame(1234.5, $result['analytics']['revenue']);
    }
}
