<?php

declare(strict_types=1);

namespace CommerceAgents\Service\SpecialtyPane;

use CommerceAgents\Agent\Tool\Capability;
use CommerceAgents\Model\AgentDefinition;
use CommerceAgents\Model\AgentRunQuery;
use CommerceAgents\Service\AgentPresets;
use CommerceAgents\Service\Approval\ApprovalVisibility;
use CommerceAgents\Service\Approval\ToolApprovalEntry;
use CommerceAgents\Service\Approval\ToolApprovals;
use CommerceAgents\Service\Merchant\TheliaReviewsGateway;
use CommerceAgents\Tool\Admin\Gateway\ReviewsGatewayInterface;

/**
 * Real "Results" tab for the customer-reviews-reply specialty (MYO-336 lot 2,
 * MYO-338): a read-only "Propositions à valider" feed built from
 * approvals of the core (reply tool) for the current
 * agent, newest first. The review itself (product/excerpt/author) is not in
 * the payload, so it's re-fetched live via ReviewsGatewayInterface::findReview() --
 * null when the review was deleted since the proposal was made, same case
 * handled by the template. This pane never approves/rejects a change itself:
 * the administrator decides in the approval console of the core.
 *
 * The gateway defaults to the real Thelia implementation rather than being a
 * plain required argument: SpecialtyResultsPaneRegistryTest (MYO-327,
 * explicitly not to be touched by MYO-338) constructs every concrete pane
 * with `new` and no arguments. Autowiring (CommerceAgents.php's
 * SpecificSpecialtyResultsPaneInterface instanceof() block) still injects
 * the aliased service in production regardless of this default.
 *
 * `hasEverRun` (MYO-338 scope amendment, CTO arbitration on MYO-336 triage):
 * an agent that ran and found nothing to propose must not look identical to
 * one that never ran -- same `hasEverRun` pattern as DailySalesSummaryResultsPane.
 * The template links the "ran but nothing to propose" case to the run history
 * (commerceagents_agents_runs) instead of re-rendering the run analysis here.
 */
final readonly class CustomerReviewsReplyResultsPane implements SpecificSpecialtyResultsPaneInterface
{
    private const TOOLS = ['commerceagents_draft_review_reply'];
    private const MAX_PROPOSALS = 20;

    public function __construct(
        private ReviewsGatewayInterface $reviewsGateway = new TheliaReviewsGateway(),
        private ToolApprovals $approvals = new ToolApprovals(),
        // Wired by the container; left out, as in the unit tests of the pane, every proposal of the agent is listed.
        private ?ApprovalVisibility $visibility = null,
    ) {
    }

    public function supports(?string $presetCode, array $capabilities): bool
    {
        return $presetCode === AgentPresets::CUSTOMER_REVIEWS_REPLY
            || (\in_array(Capability::REVIEWS_READ, $capabilities, true) && \in_array(Capability::REVIEWS_WRITE, $capabilities, true));
    }

    public function getTemplate(): string
    {
        return '@CommerceAgentsModule/backOffice/default-twig/agents/results/_customer_reviews_reply.html.twig';
    }

    public function getViewData(AgentDefinition $definition): array
    {
        return [
            'agentId' => $definition->getId(),
            'proposals' => array_map($this->toProposal(...), $this->visibleProposals($definition)),
            'totalCount' => $this->approvals->countForAgent($definition->getId(), self::TOOLS),
            'maxProposals' => self::MAX_PROPOSALS,
            'hasEverRun' => AgentRunQuery::create()->filterByAgentDefinitionId($definition->getId())->exists(),
        ];
    }

    /**
     * @return array{id: int, targetId: int, createdAt: ?\DateTimeInterface, status: string, reply: ?string,
     *               review: ?array{id: int, productRef: ?string, productTitle: ?string, rating: ?int,
     *               title: ?string, content: ?string, author: string, createdAt: ?string, hasReply: bool}}
     */
    private function toProposal(ToolApprovalEntry $entry): array
    {
        $reviewId = (int) substr($entry->target, \strlen('review:'));

        return [
            'id' => $entry->id,
            'targetId' => $reviewId,
            'createdAt' => $entry->createdAt,
            'status' => $entry->status,
            'reply' => $entry->after['reply'] ?? null,
            'review' => $this->reviewsGateway->findReview($reviewId),
        ];
    }

    /**
     * @return list<ToolApprovalEntry>
     */
    private function visibleProposals(AgentDefinition $definition): array
    {
        $proposals = $this->approvals->forAgent($definition->getId(), self::TOOLS, self::MAX_PROPOSALS);

        return null === $this->visibility ? $proposals : $this->visibility->visibleToCurrentAdmin($proposals);
    }
}
