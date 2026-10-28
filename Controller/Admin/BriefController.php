<?php

declare(strict_types=1);

namespace CommerceAgents\Controller\Admin;

use BackOfficeDefaultTwigBundle\Service\Admin\AdminAccessChecker;
use CommerceAgents\Model\AgentDefinitionQuery;
use CommerceAgents\Service\Approval\ApprovalVisibility;
use CommerceAgents\Service\Approval\BriefUrgencyClassifier;
use CommerceAgents\Service\Approval\ToolApprovalEntry;
use CommerceAgents\Service\Approval\ToolApprovals;
use CommerceAgents\Service\ScopeCatalog;
use CommerceAgents\Service\SkillCatalog;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Exception\RouteNotFoundException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Thelia\Core\Security\AccessManager;
use Thelia\Model\CategoryQuery;
use Twig\Environment;

/**
 * "Le Brief" (MYO-472, concept MYO-469): the morning digest of what the agents proposed, plus the skills library.
 * It only reads: the proposals are approvals of the core, decided in the approval console of Thelia.
 */
final readonly class BriefController
{
    /** The token the skills library forms post, kept from the former "Proposed changes" console. */
    public const CSRF_TOKEN_ID = 'commerceagents_changes';

    /** Route of the approval console of the back office (default-twig), when the installed theme ships one. */
    public const CORE_APPROVALS_ROUTE = 'admin.configuration.ai.approvals.default';

    private const PENDING_LIMIT = 100;

    private const TOOL_ICONS = [
        'commerceagents_update_price' => 'bi-tag',
        'commerceagents_update_stock' => 'bi-box-seam',
        'commerceagents_propose_restock' => 'bi-box-seam',
        'commerceagents_draft_review_reply' => 'bi-star-half',
        'commerceagents_send_email_to_customer' => 'bi-envelope',
        'commerceagents_apply_coupon_to_order' => 'bi-ticket-perforated',
        'commerceagents_send_to_channel' => 'bi-megaphone',
    ];

    public function __construct(
        private AdminAccessChecker $access,
        private ToolApprovals $approvals,
        private ApprovalVisibility $visibility,
        private SkillCatalog $skillCatalog,
        private CsrfTokenManagerInterface $csrfTokenManager,
        private UrlGeneratorInterface $urlGenerator,
        private Environment $twig,
    ) {
    }

    #[Route('/admin/merchant-agent/changes', name: 'commerceagents_changes', methods: ['GET'])]
    public function list(Request $request): Response
    {
        if ($denied = $this->access->check([], 'commerceagents', AccessManager::VIEW)) {
            return $denied;
        }

        $agentId = $request->query->get('agentId');
        $agentDefinitionId = is_numeric($agentId) ? (int) $agentId : null;

        $now = [];
        $watch = [];
        $pending = $this->visibility->visibleToCurrentAdmin($this->approvals->pending($agentDefinitionId, self::PENDING_LIMIT));
        $titles = $this->agentTitles($pending);
        foreach ($pending as $entry) {
            $rating = is_numeric($entry->before['rating'] ?? null) ? (int) $entry->before['rating'] : null;
            $card = $this->card($entry, $titles);
            if (BriefUrgencyClassifier::NOW === BriefUrgencyClassifier::classify($entry->toolName, $rating)) {
                $now[] = $card;
            } else {
                $watch[] = $card;
            }
        }

        $since = (new \DateTimeImmutable('first day of this month'))->setTime(0, 0);

        return new Response($this->twig->render('@CommerceAgentsModule/backOffice/default-twig/merchant-chat/brief.html.twig', [
            'groups' => ['now' => $now, 'watch' => $watch],
            'header' => [
                'pendingCount' => \count($pending),
                'appliedThisMonth' => $this->approvals->appliedSince($since),
            ],
            'approvalsUrl' => $this->approvalsUrl(),
            'agentId' => $agentDefinitionId,
            'csrfToken' => $this->csrfTokenManager->getToken(self::CSRF_TOKEN_ID)->getValue(),
            'skills' => $this->skillCatalog->all(),
            'guidedCategories' => $this->guidedCategories($request->getLocale()),
            'guidedCustomerScopes' => array_map(
                static fn (string $code): array => ['code' => $code, 'labelKey' => ScopeCatalog::customerScopeLabelKey($code)],
                ScopeCatalog::customerScopes(),
            ),
        ]));
    }

    /**
     * @param array<int, string> $titles agent title by definition id
     *
     * @return array<string, mixed>
     */
    private function card(ToolApprovalEntry $entry, array $titles): array
    {
        return [
            'id' => $entry->id,
            'toolName' => $entry->toolName,
            'icon' => self::TOOL_ICONS[$entry->toolName] ?? 'bi-question-circle',
            'summary' => $entry->summary,
            'agentTitle' => null === $entry->agentDefinitionId ? null : ($titles[$entry->agentDefinitionId] ?? null),
            'runUrl' => null === $entry->runId ? null : $this->urlGenerator->generate('commerceagents_agents_runs_show', ['id' => $entry->runId]),
        ];
    }

    /**
     * @param list<ToolApprovalEntry> $entries
     *
     * @return array<int, string>
     */
    private function agentTitles(array $entries): array
    {
        $ids = array_values(array_unique(array_filter(array_map(static fn (ToolApprovalEntry $entry): ?int => $entry->agentDefinitionId, $entries))));
        if ([] === $ids) {
            return [];
        }

        $titles = [];
        foreach (AgentDefinitionQuery::create()->filterById($ids)->find() as $definition) {
            $titles[$definition->getId()] = (string) $definition->getTitle();
        }

        return $titles;
    }

    private function approvalsUrl(): ?string
    {
        try {
            return $this->urlGenerator->generate(self::CORE_APPROVALS_ROUTE);
        } catch (RouteNotFoundException) {
            return null;
        }
    }

    /**
     * Shop categories for the guided settings card's "Categories covered" multi-select (MYO-508 AC2): every visible
     * category, not just ones with products, a merchant may pick a category ahead of stocking it.
     *
     * @return list<array{id: int, title: string}>
     */
    private function guidedCategories(string $locale): array
    {
        $categories = [];
        foreach (CategoryQuery::create()->filterByVisible(true)->orderByPosition()->find() as $category) {
            $category->setLocale($locale);
            $categories[] = ['id' => (int) $category->getId(), 'title' => $category->getTitle() ?? ''];
        }

        return $categories;
    }
}
