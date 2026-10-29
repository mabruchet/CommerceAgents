<?php

declare(strict_types=1);

namespace CommerceAgents\Tests\Support;

use CommerceAgents\Agent\Tool\ToolContext;
use CommerceAgents\Tool\Shopping\Gateway\CouponGatewayInterface;

class FakeCouponGateway implements CouponGatewayInterface
{
    /**
     * @param list<array{code: string, title: string, shortDescription: string, discountLabel: string, expirationDate?: ?string}>                                   $applicable
     * @param list<array{code: string, title: string, shortDescription: string, discountLabel: string, expirationDate?: ?string, threshold: float, matching: bool}> $ladder
     * @param list<array{code: string, title: string, shortDescription: string, discountLabel: string, expirationDate?: ?string}>|null                              $configured
     */
    public function __construct(
        private readonly array $applicable = [],
        private readonly array $ladder = [],
        private readonly ?array $configured = null,
    ) {
    }

    public function findApplicableCoupons(ToolContext $ctx): array
    {
        return $this->applicable;
    }

    public function findAmountTierLadder(ToolContext $ctx): array
    {
        return $this->ladder;
    }

    public function findConfiguredCoupons(ToolContext $ctx): array
    {
        return $this->configured ?? $this->applicable;
    }
}
