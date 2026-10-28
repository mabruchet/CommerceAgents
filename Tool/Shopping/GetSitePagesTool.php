<?php

declare(strict_types=1);

namespace CommerceAgents\Tool\Shopping;

use CommerceAgents\Agent\Tool\ToolContext;
use CommerceAgents\Tool\Shopping\Gateway\SitePagesGatewayInterface;
use Thelia\Domain\Ai\AiAudience;
use Thelia\Domain\Ai\Tool\AiReadToolInterface;
use Thelia\Domain\Ai\Tool\AiToolContext;
use Thelia\Domain\Ai\Tool\AsAiTool;

#[AsAiTool(
    name: 'commerceagents_get_site_pages',
    description: 'Find store pages (categories, information pages like terms or shipping, cart, account) '
            .'with their URLs, so you can link the customer to the right page. '
            .'Use the optional query to filter by title.',
    audiences: [AiAudience::Public, AiAudience::Customer],
)]
final readonly class GetSitePagesTool implements AiReadToolInterface
{
    public function __construct(
        private SitePagesGatewayInterface $sitePagesGateway,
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

        $pages = $this->sitePagesGateway->getPages($query, $toolContext->locale);

        return ['count' => \count($pages), 'pages' => $pages];
    }
}
