<?php

declare(strict_types=1);

namespace CommerceAgents\Tests\Tool\Admin;

use CommerceAgents\Tests\Support\FakeSalesVelocityGateway;
use CommerceAgents\Tests\Support\ToolTestContext;
use CommerceAgents\Tool\Admin\GetSalesVelocityTool;
use PHPUnit\Framework\TestCase;
use Thelia\Domain\Ai\Tool\AiToolContext;
use Thelia\Domain\Ai\Tool\Exception\AiToolFailedException;

class GetSalesVelocityToolTest extends TestCase
{
    private function adminContext(): AiToolContext
    {
        return ToolTestContext::legacy(isAdmin: true, adminId: 1);
    }

    public function testWeeksDefaultsToFour(): void
    {
        $gateway = new FakeSalesVelocityGateway();
        $tool = new GetSalesVelocityTool($gateway);

        $result = $tool->execute(['pse_id' => 12], $this->adminContext());

        $this->assertSame(['getSalesVelocity', 12, 4], $gateway->lastCall);
        $this->assertSame(6.0, $result['velocity']['velocityPerWeek']);
    }

    public function testWeeksIsClampedToMax(): void
    {
        $gateway = new FakeSalesVelocityGateway();
        $tool = new GetSalesVelocityTool($gateway);

        $tool->execute(['pse_id' => 12, 'weeks' => 999], $this->adminContext());

        $this->assertSame(['getSalesVelocity', 12, 12], $gateway->lastCall);
    }

    public function testWeeksIsClampedToMin(): void
    {
        $gateway = new FakeSalesVelocityGateway();
        $tool = new GetSalesVelocityTool($gateway);

        $tool->execute(['pse_id' => 12, 'weeks' => 0], $this->adminContext());

        $this->assertSame(['getSalesVelocity', 12, 1], $gateway->lastCall);
    }

    public function testGatewayErrorIsPassedThrough(): void
    {
        $gateway = new FakeSalesVelocityGateway(['error' => 'Variant not found']);
        $this->expectException(AiToolFailedException::class);
        (new GetSalesVelocityTool($gateway))->execute(['pse_id' => 999], $this->adminContext());
    }

    public function testSchema(): void
    {
        $schema = (new GetSalesVelocityTool(new FakeSalesVelocityGateway()))->inputSchema();

        $this->assertSame(['pse_id'], $schema['required']);
    }
}
