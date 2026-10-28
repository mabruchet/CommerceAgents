<?php

declare(strict_types=1);

namespace CommerceAgents\Tool\Admin;

use CommerceAgents\Agent\Tool\ToolContext;
use CommerceAgents\Tool\Admin\Gateway\AdminPagesGatewayInterface;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Domain\Ai\Tool\AiReadToolInterface;
use Thelia\Domain\Ai\Tool\AiToolContext;
use Thelia\Domain\Ai\Tool\AsAiTool;

#[AsAiTool(
    name: 'commerceagents_get_admin_pages',
    description: 'List the back-office pages (dashboard, orders, customers, products, categories, coupons, '
            .'configuration, the proposed changes console…) with their URLs, so you can send the '
            .'administrator to the right screen. Use the optional query to filter by title.',
    resource: AdminResources::HOME,
    access: AccessManager::VIEW,
)]
final readonly class GetAdminPagesTool implements AiReadToolInterface
{
    public function __construct(
        private AdminPagesGatewayInterface $adminPagesGateway,
    ) {
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => [
                'query' => ['type' => 'string', 'description' => 'Keywords matched against page titles (all pages if omitted)'],
            ],
        ];
    }

    public function execute(array $arguments, AiToolContext $context): array
    {
        $toolContext = ToolContext::fromAiContext($context);

        $query = isset($arguments['query']) && trim((string) $arguments['query']) !== '' ? trim((string) $arguments['query']) : null;

        $pages = $this->adminPagesGateway->getPages($query, $toolContext->locale);

        return ['count' => \count($pages), 'pages' => $pages];
    }
}
