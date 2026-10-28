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
use CommerceAgents\Service\Merchant\VariantChanges;

/**
 * Real "Results" tab for the stock-watch-restock specialty (MYO-336 lot 2,
 * MYO-338): a read-only "Propositions à valider" feed built from
 * approvals of the core (stock and restock tools) for the current agent,
 * newest first. This pane never approves/rejects a change itself: the
 * administrator decides in the approval console of the core.
 *
 * `hasEverRun` (MYO-338 scope amendment, CTO arbitration on MYO-336 triage):
 * an agent that ran and found nothing to propose must not look identical to
 * one that never ran -- same `hasEverRun` pattern as DailySalesSummaryResultsPane.
 * The template links the "ran but nothing to propose" case to the run history
 * (commerceagents_agents_runs) instead of re-rendering the run analysis here.
 */
final readonly class StockWatchRestockResultsPane implements SpecificSpecialtyResultsPaneInterface
{
    private const TOOLS = ['commerceagents_update_stock', 'commerceagents_propose_restock'];
    private const MAX_PROPOSALS = 20;

    public function __construct(
        private ToolApprovals $approvals = new ToolApprovals(),
        // Wired by the container; left out, as in the unit tests of the pane, every proposal of the agent is listed.
        private ?ApprovalVisibility $visibility = null,
    ) {
    }

    public function supports(?string $presetCode, array $capabilities): bool
    {
        return $presetCode === AgentPresets::STOCK_WATCH_RESTOCK
            || \in_array(Capability::INVENTORY_WRITE, $capabilities, true);
    }

    public function getTemplate(): string
    {
        return '@CommerceAgentsModule/backOffice/default-twig/agents/results/_stock_watch_restock.html.twig';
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
     * @return array{id: int, pseId: int, createdAt: ?\DateTimeInterface, status: string, pseRef: ?string, quantityBefore: mixed, quantityAfter: mixed}
     */
    private function toProposal(ToolApprovalEntry $entry): array
    {
        return [
            'id' => $entry->id,
            'pseId' => VariantChanges::pseIdOf($entry->target),
            'createdAt' => $entry->createdAt,
            'status' => $entry->status,
            'pseRef' => $entry->before['pseRef'] ?? null,
            'quantityBefore' => $entry->before['quantity'] ?? null,
            'quantityAfter' => $entry->after['quantity'] ?? null,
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
