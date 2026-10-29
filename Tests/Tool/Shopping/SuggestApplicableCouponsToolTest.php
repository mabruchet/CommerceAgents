<?php

declare(strict_types=1);

namespace CommerceAgents\Tests\Tool\Shopping;

use CommerceAgents\Agent\Tool\ToolContext;
use CommerceAgents\Tests\Support\FakeCouponGateway;
use CommerceAgents\Tool\Shopping\SuggestApplicableCouponsTool;
use PHPUnit\Framework\TestCase;

class SuggestApplicableCouponsToolTest extends TestCase
{
    public function testReturnsOnlyWhatTheGatewaySays(): void
    {
        $coupons = [
            ['code' => 'WELCOME10', 'title' => 'Bienvenue', 'shortDescription' => '', 'discountLabel' => '-10%'],
        ];
        $tool = new SuggestApplicableCouponsTool(new FakeCouponGateway($coupons));

        $result = $tool->execute([], new ToolContext());

        $this->assertSame($coupons, $result['coupons']);
    }

    public function testReturnsEmptyListWhenNothingIsEligible(): void
    {
        $tool = new SuggestApplicableCouponsTool(new FakeCouponGateway());

        $this->assertSame([], $tool->execute([], new ToolContext())['coupons']);
    }

    public function testDeniedForAdmin(): void
    {
        $tool = new SuggestApplicableCouponsTool(new FakeCouponGateway());

        $this->assertFalse($tool->isAllowed(new ToolContext(isAdmin: true)));
        $this->assertTrue($tool->isAllowed(new ToolContext(isAdmin: false)));
    }
}
