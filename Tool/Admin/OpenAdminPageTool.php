<?php

declare(strict_types=1);

namespace CommerceAgents\Tool\Admin;

use CommerceAgents\Agent\Tool\ToolContext;
use CommerceAgents\Tool\Shopping\Gateway\SiteUrlValidatorInterface;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Domain\Ai\Tool\AiReadToolInterface;
use Thelia\Domain\Ai\Tool\AiToolContext;
use Thelia\Domain\Ai\Tool\AsAiTool;
use Thelia\Domain\Ai\Tool\Exception\AiToolFailedException;

#[AsAiTool(
    name: 'commerceagents_open_admin_page',
    description: 'Navigate the administrator\'s browser directly to a back-office page. '
            .'Use a URL returned by commerceagents_get_admin_pages (or another tool result). Only back-office URLs of '
            .'this store are allowed. Prefer this over just giving a link when the administrator asks '
            .'to open or go to a screen.',
    resource: AdminResources::HOME,
    access: AccessManager::VIEW,
    mcp: false,
)]
final readonly class OpenAdminPageTool implements AiReadToolInterface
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
                'url' => ['type' => 'string', 'description' => 'Back-office page URL from a previous tool result'],
            ],
            'required' => ['url'],
        ];
    }

    public function execute(array $arguments, AiToolContext $context): array
    {
        $toolContext = ToolContext::fromAiContext($context);

        $url = trim((string) $arguments['url']);

        if ($url === '' || !$this->siteUrlValidator->isSiteUrl($url) || !$this->isBackOfficePath($url)) {
            throw new AiToolFailedException('Only back-office pages of this store can be opened');
        }

        return [
            'navigation' => ['url' => $url],
            'message' => 'The administrator is being redirected to this page. Tell them briefly where they are going.',
        ];
    }

    private function isBackOfficePath(string $url): bool
    {
        $path = str_starts_with($url, '/') ? $url : (string) (parse_url($url, \PHP_URL_PATH) ?? '');

        return $path === '/admin' || str_starts_with($path, '/admin/');
    }
}
