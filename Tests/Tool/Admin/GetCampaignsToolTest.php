<?php

declare(strict_types=1);

namespace CommerceAgents\Tests\Tool\Admin;

use CommerceAgents\Agent\Tool\ToolContext;
use CommerceAgents\Tests\Support\ToolTestContext;
use CommerceAgents\Tool\Admin\Gateway\CampaignGatewayInterface;
use CommerceAgents\Tool\Admin\GetCampaignsTool;
use PHPUnit\Framework\TestCase;
use Thelia\Domain\Ai\Tool\AiToolContext;

class FakeCampaignGateway implements CampaignGatewayInterface
{
    /** @var array<string, mixed> */
    public array $lastCall = [];

    /**
     * @param array{coupons: list<array{code: string, title: string, enabled: bool, expirationDate: ?string, usageLeft: int}>, sales: list<array{title: string, active: bool, startDate: ?string, endDate: ?string}>} $campaigns
     * @param list<int>                                                                                                                                                                                               $activeSaleProductIds
     */
    public function __construct(
        private readonly array $campaigns = ['coupons' => [], 'sales' => []],
        private readonly array $activeSaleProductIds = [],
    ) {
    }

    public function getCampaigns(bool $activeOnly, ToolContext $ctx): array
    {
        $this->lastCall = ['activeOnly' => $activeOnly];

        return $this->campaigns;
    }

    public function isProductOnActiveSale(int $productId, ToolContext $ctx): bool
    {
        return \in_array($productId, $this->activeSaleProductIds, true);
    }
}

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
