<?php

declare(strict_types=1);

namespace CommerceAgents\Tool\Shopping;

use CommerceAgents\Agent\Tool\ToolContext;
use CommerceAgents\Tool\Shopping\Gateway\CategoryGatewayInterface;
use Thelia\Domain\Ai\AiAudience;
use Thelia\Domain\Ai\Tool\AiReadToolInterface;
use Thelia\Domain\Ai\Tool\AiToolContext;
use Thelia\Domain\Ai\Tool\AsAiTool;

#[AsAiTool(
    name: 'commerceagents_get_categories',
    description: 'List the product categories of the store with their product count and public URL. '
            .'Use it to know what the store actually sells before answering that something does not '
            .'exist, then pass a category_id to commerceagents_search_products to list its products.',
    audiences: [AiAudience::Public, AiAudience::Customer],
)]
final readonly class GetCategoriesTool implements AiReadToolInterface
{
    private const MAX_CATEGORIES = 40;

    public function __construct(
        private CategoryGatewayInterface $categoryGateway,
    ) {
    }

    public function inputSchema(): array
    {
        return ['type' => 'object', 'additionalProperties' => false, 'properties' => new \stdClass(), 'required' => []];
    }

    public function execute(array $arguments, AiToolContext $context): array
    {
        $toolContext = ToolContext::fromAiContext($context);

        $categories = $this->categoryGateway->getCategories($toolContext->locale, self::MAX_CATEGORIES);

        return ['count' => \count($categories), 'categories' => $categories];
    }
}
