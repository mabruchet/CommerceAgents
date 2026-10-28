<?php

declare(strict_types=1);

namespace CommerceAgents\Tool\Admin;

use CommerceAgents\Agent\Tool\ToolContext;
use CommerceAgents\Tool\Admin\Gateway\CustomerOrdersGatewayInterface;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Domain\Ai\Tool\AiReadToolInterface;
use Thelia\Domain\Ai\Tool\AiToolContext;
use Thelia\Domain\Ai\Tool\AiToolRisk;
use Thelia\Domain\Ai\Tool\AsAiTool;
use Thelia\Domain\Ai\Tool\Exception\AiToolFailedException;

/**
 * Admin-side per-customer order history (MYO-286 item 2): commerceagents_get_analytics only
 * gives the shop-wide aggregate, this completes the 360° customer view
 * started by commerceagents_get_customer_profile with the detail an aggregate cannot give.
 */
#[AsAiTool(
    name: 'commerceagents_get_customer_orders',
    description: 'List the order history of a given customer by id: reference, date, status and total for each order. '
            .'For merchant/support use, not the customer-facing get_orders.',
    resource: AdminResources::ORDER,
    access: AccessManager::VIEW,
    risks: [AiToolRisk::PrivateData],
)]
final readonly class GetCustomerOrdersTool implements AiReadToolInterface
{
    private const DEFAULT_LIMIT = 10;
    private const MAX_LIMIT = 50;

    public function __construct(
        private CustomerOrdersGatewayInterface $customerOrdersGateway,
    ) {
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => [
                'customer_id' => ['type' => 'integer', 'description' => 'Customer id, e.g. from commerceagents_get_customer_profile'],
                'limit' => ['type' => 'integer', 'description' => 'Max orders to return (default 10, max 50)'],
            ],
            'required' => ['customer_id'],
        ];
    }

    public function execute(array $arguments, AiToolContext $context): array
    {
        $toolContext = ToolContext::fromAiContext($context);

        $customerId = (int) $arguments['customer_id'];
        if ($customerId <= 0) {
            throw new AiToolFailedException('customer_id must be a positive integer');
        }

        $limit = min(max(1, (int) ($arguments['limit'] ?? self::DEFAULT_LIMIT)), self::MAX_LIMIT);

        return ['orders' => $this->customerOrdersGateway->getOrdersForCustomer($customerId, $limit, $toolContext)];
    }
}
