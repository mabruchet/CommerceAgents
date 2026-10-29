<?php

declare(strict_types=1);

namespace CommerceAgents\Tool\Admin\Gateway;

use CommerceAgents\Agent\Tool\ToolContext;

interface CampaignGatewayInterface
{
    /**
     * @return array{coupons: list<array{code: string, title: string, enabled: bool, expirationDate: ?string, usageLeft: int}>,
     *               sales: list<array{title: string, active: bool, startDate: ?string, endDate: ?string}>}
     */
    public function getCampaigns(bool $activeOnly, ToolContext $ctx): array;

    /**
     * Whether the given product is currently attached to an active catalog
     * sale: raises the urgency of a low-stock restock proposal.
     */
    public function isProductOnActiveSale(int $productId, ToolContext $ctx): bool;
}
