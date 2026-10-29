<?php

declare(strict_types=1);

namespace CommerceAgents\Tests\Tool\Approval;

use Thelia\Domain\Ai\Tool\AiToolCallStatus;
use Thelia\Model\Admin;
use Thelia\Model\Coupon;
use Thelia\Model\Order;
use Thelia\Model\OrderCoupon;
use Thelia\Model\OrderCouponQuery;

/**
 * A coupon on an order: nothing is attached before an administrator approves, and the approval refuses an
 * order whose coupons are no longer the ones the proposal saw.
 */
final class OrderCouponApprovalTest extends ApprovedToolTestCase
{
    private Admin $admin;

    private Order $order;

    private Coupon $coupon;

    protected function setUp(): void
    {
        parent::setUp();

        $factory = $this->createFixtureFactory();
        $this->admin = $factory->admin();
        $this->order = $factory->order();
        $this->coupon = $factory->coupon(['code' => 'WELCOME10']);
    }

    /**
     * @return array{order_id: int, coupon_code: string}
     */
    private function arguments(): array
    {
        return ['order_id' => $this->order->getId(), 'coupon_code' => 'WELCOME10'];
    }

    private function attach(string $code): void
    {
        (new OrderCoupon())
            ->setOrderId($this->order->getId())->setCode($code)->setType('t')->setSerializedEffects('[]')->setAmount('1')
            ->setTitle('t')->setShortDescription('')->setDescription('')->setExpirationDate(new \DateTime('+1 month'))
            ->setIsCumulative(false)->setIsRemovingPostage(false)->setIsAvailableOnSpecialOffers(false)
            ->setSerializedConditions('[]')->setPerCustomerUsageCount(false)->save();
    }

    private function carried(): int
    {
        return OrderCouponQuery::create()->filterByOrderId($this->order->getId())->count();
    }

    public function testNothingIsAttachedBeforeTheApprovalThenTheCouponIsAttachedOnce(): void
    {
        $id = $this->propose($this->admin, 'commerceagents_apply_coupon_to_order', $this->arguments());

        self::assertSame(0, $this->carried());

        $this->assertApplied($this->approve($this->admin, $id));

        self::assertSame(1, $this->carried());
        self::assertSame('WELCOME10', OrderCouponQuery::create()->filterByOrderId($this->order->getId())->findOne()->getCode());
        $this->assertASecondDecisionIsRefused($this->admin, $id);
        self::assertSame(1, $this->carried());
    }

    public function testACouponAppliedMeanwhileMakesTheApprovalFail(): void
    {
        $id = $this->propose($this->admin, 'commerceagents_apply_coupon_to_order', $this->arguments());
        $this->attach('WELCOME10');

        $this->assertFailedWith($this->approve($this->admin, $id), 'Coupon "WELCOME10" is already applied to this order.');

        self::assertSame(1, $this->carried());
    }

    public function testAnotherCouponAddedMeanwhileMakesTheApprovalFail(): void
    {
        $id = $this->propose($this->admin, 'commerceagents_apply_coupon_to_order', $this->arguments());
        $this->attach('OTHER');

        $this->assertFailedWith($this->approve($this->admin, $id), 'The coupons of the order changed since the proposal.');

        self::assertSame(1, $this->carried());
    }

    public function testAnUnknownCouponIsRefusedAtTheProposal(): void
    {
        $result = $this->ask($this->admin, 'commerceagents_apply_coupon_to_order', ['order_id' => $this->order->getId(), 'coupon_code' => 'NOPE']);

        self::assertSame(AiToolCallStatus::Failed, $result->status);
        self::assertNull($result->approvalId);
    }

    public function testAnAdministratorWithoutRightsOnOrdersIsNeverOfferedTheTool(): void
    {
        $restricted = $this->createFixtureFactory()->restrictedAdmin(['admin.customer' => ['VIEW']]);

        self::assertSame(AiToolCallStatus::UnknownTool, $this->ask($restricted, 'commerceagents_apply_coupon_to_order', $this->arguments())->status);
    }
}
