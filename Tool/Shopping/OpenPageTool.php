<?php

declare(strict_types=1);

namespace CommerceAgents\Tool\Shopping;

use CommerceAgents\Agent\Tool\ToolContext;
use CommerceAgents\Tool\Shopping\Gateway\SiteUrlValidatorInterface;
use Thelia\Domain\Ai\AiAudience;
use Thelia\Domain\Ai\Tool\AiReadToolInterface;
use Thelia\Domain\Ai\Tool\AiToolContext;
use Thelia\Domain\Ai\Tool\AsAiTool;
use Thelia\Domain\Ai\Tool\Exception\AiToolFailedException;

#[AsAiTool(
    name: 'commerceagents_open_page',
    description: 'Navigate the visitor\'s browser directly to a store page (product page, category, cart, '
            .'information page…). Use a URL returned by commerceagents_get_site_pages, commerceagents_search_products, commerceagents_get_product_details '
            .'or prepare_checkout. Only store URLs are allowed. Prefer this over just giving a link when the '
            .'visitor asks to see or go to a page.',
    audiences: [AiAudience::Public, AiAudience::Customer],
    mcp: false,
)]
final readonly class OpenPageTool implements AiReadToolInterface
{
    public function __construct(
        private SiteUrlValidatorInterface $siteUrlValidator,
    ) {
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => [
                'url' => ['type' => 'string', 'description' => 'Store page URL from a previous tool result'],
            ],
            'required' => ['url'],
        ];
    }

    public function execute(array $arguments, AiToolContext $context): array
    {
        $toolContext = ToolContext::fromAiContext($context);

        $url = trim((string) $arguments['url']);

        if ($url === '' || !$this->siteUrlValidator->isSiteUrl($url)) {
            throw new AiToolFailedException('Only store URLs can be opened');
        }

        return [
            'navigation' => ['url' => $url],
            'message' => 'The visitor is being redirected to this page. Tell them briefly where they are going.',
        ];
    }
}
