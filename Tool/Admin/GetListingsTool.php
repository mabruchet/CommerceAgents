<?php

declare(strict_types=1);

namespace CommerceAgents\Tool\Admin;

use CommerceAgents\Agent\Tool\ToolContext;
use CommerceAgents\Tool\Admin\Gateway\CatalogAdminGatewayInterface;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Domain\Ai\Tool\AiReadToolInterface;
use Thelia\Domain\Ai\Tool\AiToolContext;
use Thelia\Domain\Ai\Tool\AiToolRisk;
use Thelia\Domain\Ai\Tool\AsAiTool;

#[AsAiTool(
    name: 'commerceagents_get_listings',
    description: 'List catalog products with their visibility, position and categories. '
            .'Optional search on titles, paginated with limit/offset.',
    resource: AdminResources::PRODUCT,
    access: AccessManager::VIEW,
    risks: [AiToolRisk::PrivateData],
)]
final readonly class GetListingsTool implements AiReadToolInterface
{
    private const DEFAULT_LIMIT = 10;
    private const MAX_LIMIT = 50;

    public function __construct(
        private CatalogAdminGatewayInterface $catalogAdminGateway,
    ) {
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => [
                'search' => ['type' => 'string', 'description' => 'Search keywords on product titles'],
                'limit' => ['type' => 'integer', 'description' => 'Max results (default 10, max 50)'],
                'offset' => ['type' => 'integer', 'description' => 'Pagination offset (default 0)'],
            ],
        ];
    }

    public function execute(array $arguments, AiToolContext $context): array
    {
        $toolContext = ToolContext::fromAiContext($context);

        $listings = $this->catalogAdminGateway->getListings(
            search: isset($arguments['search']) && trim((string) $arguments['search']) !== '' ? trim((string) $arguments['search']) : null,
            limit: min(max(1, (int) ($arguments['limit'] ?? self::DEFAULT_LIMIT)), self::MAX_LIMIT),
            offset: max(0, (int) ($arguments['offset'] ?? 0)),
            ctx: $toolContext,
        );

        return ['count' => \count($listings), 'listings' => $listings];
    }
}
