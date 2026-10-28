<?php

declare(strict_types=1);

namespace CommerceAgents\Tool\Admin;

use CommerceAgents\Service\Merchant\OrderCoupons;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Domain\Ai\Tool\AiApprovedChange;
use Thelia\Domain\Ai\Tool\AiChangeProposal;
use Thelia\Domain\Ai\Tool\AiToolContext;
use Thelia\Domain\Ai\Tool\AiWriteToolInterface;
use Thelia\Domain\Ai\Tool\AsAiTool;

/**
 * Applies an existing coupon code to an existing order: a customer-service gesture, never a coupon creation.
 * Coupon creation (code + conditions + effects) is not possible through this module.
 */
#[AsAiTool(
    name: 'commerceagents_apply_coupon_to_order',
    description: 'Proposes to apply an existing coupon code to an existing order. '
        .'Nothing is modified until an administrator approves it. '
        .'The coupon must already exist and be enabled; this tool never creates a new coupon.',
    resource: AdminResources::ORDER,
    access: AccessManager::UPDATE,
)]
final readonly class ApplyCouponTool implements AiWriteToolInterface
{
    public function __construct(
        private OrderCoupons $coupons,
    ) {
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => [
                'order_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Order id, e.g. from commerceagents_get_customer_orders'],
                'coupon_code' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 64, 'description' => 'Code of an existing, enabled coupon'],
            ],
            'required' => ['order_id', 'coupon_code'],
        ];
    }

    public function propose(array $arguments, AiToolContext $context): AiChangeProposal
    {
        $orderId = (int) $arguments['order_id'];
        $proposal = $this->coupons->propose($orderId, trim((string) $arguments['coupon_code']));

        return new AiChangeProposal(
            OrderCoupons::target($orderId),
            \sprintf('Apply coupon %s to order %s', $proposal['after']['code'], $proposal['before']['orderRef']),
            $proposal['before'],
            $proposal['after'],
        );
    }

    public function apply(AiApprovedChange $change): void
    {
        $this->coupons->apply(OrderCoupons::orderIdOf($change->target), $change->before, $change->after);
    }
}
