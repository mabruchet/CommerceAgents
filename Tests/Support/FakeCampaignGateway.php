<?php

declare(strict_types=1);

namespace CommerceAgents\Tests\Support;

use CommerceAgents\Agent\Tool\ToolContext;
use CommerceAgents\Tool\Admin\Gateway\CampaignGatewayInterface;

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
