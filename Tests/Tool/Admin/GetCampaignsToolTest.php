<?php

declare(strict_types=1);

namespace CommerceAgents\Tests\Tool\Admin;

use CommerceAgents\Tests\Support\FakeCampaignGateway;
use CommerceAgents\Tests\Support\ToolTestContext;
use CommerceAgents\Tool\Admin\GetCampaignsTool;
use PHPUnit\Framework\TestCase;
use Thelia\Domain\Ai\Tool\AiToolContext;

class GetCampaignsToolTest extends TestCase
{
    private function adminContext(): AiToolContext
    {
        return ToolTestContext::legacy(isAdmin: true, adminId: 1);
    }

    public function testActiveOnlyDefaultsTrue(): void
    {
        $gateway = new FakeCampaignGateway(['coupons' => [['code' => 'WELCOME10', 'title' => 'Welcome', 'enabled' => true, 'expirationDate' => null, 'usageLeft' => 1]], 'sales' => []]);
        $tool = new GetCampaignsTool($gateway);

        $result = $tool->execute([], $this->adminContext());
        $this->assertTrue($gateway->lastCall['activeOnly']);
        $this->assertSame('WELCOME10', $result['campaigns']['coupons'][0]['code']);

        $tool->execute(['active_only' => false], $this->adminContext());
        $this->assertFalse($gateway->lastCall['activeOnly']);
    }
}
