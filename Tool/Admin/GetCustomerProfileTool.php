<?php

declare(strict_types=1);

namespace CommerceAgents\Tool\Admin;

use CommerceAgents\Agent\Tool\ToolContext;
use CommerceAgents\Tool\Admin\Gateway\CustomerAdminGatewayInterface;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Domain\Ai\Tool\AiReadToolInterface;
use Thelia\Domain\Ai\Tool\AiToolContext;
use Thelia\Domain\Ai\Tool\AiToolRisk;
use Thelia\Domain\Ai\Tool\AsAiTool;
use Thelia\Domain\Ai\Tool\Exception\AiToolFailedException;

/**
 * Admin-side counterpart of get_my_profile (MYO-286 item 1): "what do we know
 * about this customer" for a merchant agent, given a customer_id rather than
 * the caller's own session. Exposes only what a support/sales conversation
 * needs — never the full Customer entity (MYO-286 architecture constraint 4).
 */
#[AsAiTool(
    name: 'commerceagents_get_customer_profile',
    description: 'Get the profile of a given customer by id: name, email, default address, registration date '
            .'and a link to their admin record. For merchant/support use, not the customer-facing get_my_profile.',
    resource: AdminResources::CUSTOMER,
    access: AccessManager::VIEW,
    risks: [AiToolRisk::PrivateData],
)]
final readonly class GetCustomerProfileTool implements AiReadToolInterface
{
    public function __construct(
        private CustomerAdminGatewayInterface $customerAdminGateway,
    ) {
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => [
                'customer_id' => ['type' => 'integer', 'description' => 'Customer id, e.g. from commerceagents_get_customer_orders or an order lookup'],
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

        $profile = $this->customerAdminGateway->getCustomerProfile($customerId, $toolContext->locale);

        if ($profile === null) {
            throw new AiToolFailedException(\sprintf('No customer found with id %d', $customerId));
        }

        return ['profile' => $profile];
    }
}
