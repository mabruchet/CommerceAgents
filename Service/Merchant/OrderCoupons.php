<?php

declare(strict_types=1);

namespace CommerceAgents\Service\Merchant;

use Thelia\Domain\Ai\Tool\Exception\AiStaleChangeException;
use Thelia\Domain\Ai\Tool\Exception\AiToolFailedException;
use Thelia\Model\CouponQuery;
use Thelia\Model\OrderCoupon;
use Thelia\Model\OrderCouponQuery;
use Thelia\Model\OrderQuery;

/**
 * What the approved coupon tool reads and writes on an order: the proposal records the coupon as it was, the
 * application refuses to write when the order is gone or already carries the coupon.
 */
final readonly class OrderCoupons
{
    private const TARGET_PREFIX = 'order:';

    public static function target(int $orderId): string
    {
        return self::TARGET_PREFIX.$orderId;
    }

    public static function orderIdOf(string $target): int
    {
        return (int) substr($target, \strlen(self::TARGET_PREFIX));
    }

    /**
     * @return array{before: array<string, mixed>, after: array<string, mixed>}
     *
     * @throws AiToolFailedException when the order or the coupon is unknown, or the coupon is expired or already applied
     */
    public function propose(int $orderId, string $couponCode): array
    {
        $order = OrderQuery::create()->findPk($orderId) ?? throw new AiToolFailedException('Order not found.');
        $coupon = CouponQuery::create()->filterByIsEnabled(true)->findOneByCode($couponCode)
            ?? throw new AiToolFailedException(\sprintf('No enabled coupon found for code "%s".', $couponCode));

        $expirationDate = $coupon->getExpirationDate();
        if (null !== $expirationDate && $expirationDate < new \DateTime()) {
            throw new AiToolFailedException(\sprintf('Coupon "%s" has expired.', $couponCode));
        }

        if ($this->isApplied($orderId, $couponCode)) {
            throw new AiToolFailedException(\sprintf('Coupon "%s" is already applied to order %d.', $couponCode, $orderId));
        }

        return [
            'before' => [
                'orderRef' => $order->getRef(),
                'existingCouponCodes' => array_values(array_filter(array_map(
                    static fn (OrderCoupon $orderCoupon): ?string => $orderCoupon->getCode(),
                    iterator_to_array(OrderCouponQuery::create()->filterByOrderId($orderId)->find()),
                ))),
            ],
            'after' => [
                'code' => $coupon->getCode(),
                'type' => $coupon->getType(),
                'amount' => (string) $coupon->getAmount(),
                'serializedEffects' => $coupon->getSerializedEffects(),
                'title' => $coupon->getTitle(),
                'shortDescription' => $coupon->getShortDescription(),
                'description' => $coupon->getDescription(),
                'expirationDate' => $expirationDate?->format(\DateTimeInterface::ATOM),
                'isCumulative' => (bool) $coupon->getIsCumulative(),
                'isRemovingPostage' => (bool) $coupon->getIsRemovingPostage(),
                'isAvailableOnSpecialOffers' => (bool) $coupon->getIsAvailableOnSpecialOffers(),
                'serializedConditions' => $coupon->getSerializedConditions(),
                'perCustomerUsageCount' => (bool) $coupon->getPerCustomerUsageCount(),
            ],
        ];
    }

    /**
     * @param array<string, mixed> $before the coupons the order carried when the change was proposed
     * @param array<string, mixed> $after  the coupon to attach
     *
     * @throws AiStaleChangeException when the order is gone or its coupons are no longer the ones the proposal saw
     */
    public function apply(int $orderId, array $before, array $after): void
    {
        if (null === OrderQuery::create()->findPk($orderId)) {
            throw new AiStaleChangeException('The order no longer exists.');
        }

        $code = (string) ($after['code'] ?? '');
        if ('' === $code || $this->isApplied($orderId, $code)) {
            throw new AiStaleChangeException(\sprintf('Coupon "%s" is already applied to this order.', $code));
        }

        $current = array_values(array_filter(array_map(
            static fn (OrderCoupon $orderCoupon): ?string => $orderCoupon->getCode(),
            iterator_to_array(OrderCouponQuery::create()->filterByOrderId($orderId)->find()),
        )));
        $expected = array_values((array) ($before['existingCouponCodes'] ?? []));
        sort($current);
        sort($expected);
        if ($current !== $expected) {
            throw new AiStaleChangeException('The coupons of the order changed since the proposal.');
        }

        (new OrderCoupon())
            ->setOrderId($orderId)
            ->setCode($code)
            ->setType((string) $after['type'])
            ->setSerializedEffects((string) ($after['serializedEffects'] ?? '[]'))
            ->setAmount((string) ($after['amount'] ?? 0))
            ->setTitle((string) $after['title'])
            ->setShortDescription((string) $after['shortDescription'])
            ->setDescription((string) $after['description'])
            ->setExpirationDate($after['expirationDate'] ?? null)
            ->setIsCumulative($after['isCumulative'] ?? false)
            ->setIsRemovingPostage($after['isRemovingPostage'] ?? false)
            ->setIsAvailableOnSpecialOffers($after['isAvailableOnSpecialOffers'] ?? false)
            ->setSerializedConditions((string) ($after['serializedConditions'] ?? '[]'))
            ->setPerCustomerUsageCount($after['perCustomerUsageCount'] ?? false)
            ->save();
    }

    private function isApplied(int $orderId, string $code): bool
    {
        return OrderCouponQuery::create()->filterByOrderId($orderId)->filterByCode($code)->exists();
    }
}
