<?php

declare(strict_types=1);

namespace CommerceAgents\Tool\Admin;

use CommerceAgents\Agent\Tool\ToolContext;
use CommerceAgents\Tool\Admin\Gateway\CampaignGatewayInterface;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Domain\Ai\Tool\AiReadToolInterface;
use Thelia\Domain\Ai\Tool\AiToolContext;
use Thelia\Domain\Ai\Tool\AiToolRisk;
use Thelia\Domain\Ai\Tool\AsAiTool;

#[AsAiTool(
    name: 'commerceagents_get_campaigns',
    description: 'List store campaigns: discount coupons and catalog sales, with their dates and status. '
            .'By default only active campaigns; set active_only to false for the full history.',
    resource: AdminResources::COUPON,
    access: AccessManager::VIEW,
    risks: [AiToolRisk::PrivateData],
)]
final readonly class GetCampaignsTool implements AiReadToolInterface
{
    public function __construct(
        private CampaignGatewayInterface $campaignGateway,
    ) {
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => [
                'active_only' => ['type' => 'boolean', 'description' => 'Only active campaigns (default true)'],
            ],
        ];
    }

    public function execute(array $arguments, AiToolContext $context): array
    {
        $toolContext = ToolContext::fromAiContext($context);

        $activeOnly = (bool) ($arguments['active_only'] ?? true);

        return ['campaigns' => $this->campaignGateway->getCampaigns($activeOnly, $toolContext)];
    }
}
