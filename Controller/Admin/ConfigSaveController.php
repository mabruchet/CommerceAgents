<?php

declare(strict_types=1);

namespace CommerceAgents\Controller\Admin;

use BackOfficeDefaultTwigBundle\Service\Admin\AdminAccessChecker;
use CommerceAgents\CommerceAgents;
use CommerceAgents\Hook\Admin\AdminHookManager;
use CommerceAgents\Service\AgentConfigService;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Thelia\Core\Security\AccessManager;

/**
 * Saves the behaviour settings of the assistants. The AI connection, the models
 * and the budgets are the core's, set in the AI settings of Thelia.
 */
final readonly class ConfigSaveController
{
    private const TOGGLES = ['enable_front_chat', 'enable_cart', 'enable_checkout', 'enable_orders'];

    private const TABS = ['assistants', 'channels'];

    public function __construct(
        private AdminAccessChecker $access,
        private CsrfTokenManagerInterface $csrfTokenManager,
        private UrlGeneratorInterface $urlGenerator,
        private AgentConfigService $configService,
    ) {
    }

    #[Route('/admin/module/commerceagents/save', name: 'commerceagents_config_save', methods: ['POST'])]
    public function save(Request $request): Response
    {
        if ($denied = $this->guard($request)) {
            return $denied;
        }

        CommerceAgents::setConfigValue('assistant_name', trim((string) $request->request->get('assistant_name')) ?: 'Alex');
        $this->configService->setMaxProactivePrompts((int) $request->request->get('max_proactive_prompts', 2));
        $this->configService->setLowStockThreshold((int) $request->request->get('low_stock_threshold', 5));
        CommerceAgents::setConfigValue('policy_content_ids', trim((string) $request->request->get('policy_content_ids')));

        foreach (self::TOGGLES as $toggle) {
            CommerceAgents::setConfigValue($toggle, $request->request->get($toggle) === '1' ? '1' : '0');
        }

        return $this->redirectToConfiguration((string) $request->request->get('_tab', 'assistants'));
    }

    private function guard(Request $request): ?Response
    {
        if ($denied = $this->access->check([], 'commerceagents', AccessManager::UPDATE)) {
            return $denied;
        }

        $token = new CsrfToken(AdminHookManager::CSRF_TOKEN_ID, (string) $request->request->get('_token'));
        if (!$this->csrfTokenManager->isTokenValid($token)) {
            return new Response('Invalid CSRF token', Response::HTTP_FORBIDDEN);
        }

        return null;
    }

    private function redirectToConfiguration(?string $tab = null): RedirectResponse
    {
        $url = $this->urlGenerator->generate('admin.module.configure', ['module_code' => 'CommerceAgents']);

        return new RedirectResponse(\in_array($tab, self::TABS, true) ? $url.'#'.$tab : $url);
    }
}
