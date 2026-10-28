<?php

declare(strict_types=1);

namespace CommerceAgents\Tool\Admin;

use CommerceAgents\Agent\Tool\ToolContext;
use CommerceAgents\Service\Merchant\VariantChanges;
use CommerceAgents\Tool\Admin\Gateway\CampaignGatewayInterface;
use CommerceAgents\Tool\Admin\Gateway\SalesVelocityGatewayInterface;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Domain\Ai\Tool\AiApprovedChange;
use Thelia\Domain\Ai\Tool\AiChangeProposal;
use Thelia\Domain\Ai\Tool\AiToolContext;
use Thelia\Domain\Ai\Tool\AiWriteToolInterface;
use Thelia\Domain\Ai\Tool\AsAiTool;
use Thelia\Domain\Ai\Tool\Exception\AiToolFailedException;

/**
 * Turns a low-stock signal into a costed restock proposal: current stock and observed sales velocity
 * (commerceagents_get_sales_velocity) decide how many units to reorder and when stock runs out, and an
 * active-campaign check (commerceagents_get_campaigns) raises the urgency. The proposal is the new stock level of
 * the variant, approved by an administrator like the one of commerceagents_update_stock; the velocity figures ride
 * in the `after` state so the approver sees them.
 */
#[AsAiTool(
    name: 'commerceagents_propose_restock',
    description: 'Computes a costed restock proposal for one product variant: remaining stock, observed sales '
        .'velocity, estimated stockout date and proposed reorder quantity, flagging whether the product is '
        .'under an active promotional campaign. The new stock quantity is proposed; nothing '
        .'is modified until an administrator approves it. '
        .'Use pse_id from commerceagents_get_inventory; call commerceagents_get_sales_velocity first if you need the raw figures.',
    resource: AdminResources::PRODUCT,
    access: AccessManager::UPDATE,
)]
final readonly class ProposeRestockTool implements AiWriteToolInterface
{
    private const DEFAULT_VELOCITY_WINDOW_WEEKS = 4;
    private const MAX_VELOCITY_WINDOW_WEEKS = 12;
    private const DEFAULT_COVERAGE_WEEKS = 6;

    public function __construct(
        private SalesVelocityGatewayInterface $salesVelocityGateway,
        private CampaignGatewayInterface $campaignGateway,
        private VariantChanges $variants,
    ) {
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => [
                'pse_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Variant id as returned by commerceagents_get_inventory'],
                'velocity_window_weeks' => ['type' => 'integer', 'minimum' => 1, 'maximum' => self::MAX_VELOCITY_WINDOW_WEEKS, 'description' => 'Sliding window used to measure velocity (default 4, max 12)'],
                'coverage_weeks' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Weeks of demand the proposed reorder should cover (default 6)'],
            ],
            'required' => ['pse_id'],
        ];
    }

    public function propose(array $arguments, AiToolContext $context): AiChangeProposal
    {
        $toolContext = ToolContext::fromAiContext($context);
        $velocityWeeks = min(max(1, (int) ($arguments['velocity_window_weeks'] ?? self::DEFAULT_VELOCITY_WINDOW_WEEKS)), self::MAX_VELOCITY_WINDOW_WEEKS);
        $coverageWeeks = max(1, (int) ($arguments['coverage_weeks'] ?? self::DEFAULT_COVERAGE_WEEKS));

        $velocity = $this->salesVelocityGateway->getSalesVelocity((int) $arguments['pse_id'], $velocityWeeks, $toolContext);
        if (isset($velocity['error'])) {
            throw new AiToolFailedException((string) $velocity['error']);
        }

        $currentStock = $velocity['quantity'];
        $velocityPerWeek = $velocity['velocityPerWeek'];
        $onActiveCampaign = $this->campaignGateway->isProductOnActiveSale($velocity['productId'], $toolContext);

        $estimatedStockoutDate = $velocityPerWeek > 0
            ? (new \DateTime())->modify(\sprintf('+%d days', (int) ceil(($currentStock / $velocityPerWeek) * 7)))->format('Y-m-d')
            : null;

        $targetCoverageStock = (int) ceil($velocityPerWeek * $coverageWeeks);
        $proposedQuantity = max(0, $targetCoverageStock - (int) ceil($currentStock));

        if ($proposedQuantity <= 0) {
            throw new AiToolFailedException(\sprintf('Current stock already covers %d week(s) of demand at the observed velocity; no restock proposed.', $coverageWeeks));
        }

        $newQuantity = $currentStock + $proposedQuantity;

        return new AiChangeProposal(
            VariantChanges::target($velocity['pseId']),
            \sprintf('Restock of %s: stock %s → %s (+%d, sales %s per week)', $velocity['pseRef'], $currentStock, $newQuantity, $proposedQuantity, $velocityPerWeek),
            ['quantity' => (float) $currentStock, 'pseRef' => $velocity['pseRef']],
            [
                'quantity' => (float) $newQuantity,
                'pseRef' => $velocity['pseRef'],
                'velocityPerWeek' => $velocityPerWeek,
                'estimatedStockoutDate' => $estimatedStockoutDate,
                'onActiveCampaign' => $onActiveCampaign,
                'proposedQuantity' => $proposedQuantity,
            ],
        );
    }

    public function apply(AiApprovedChange $change): void
    {
        $this->variants->applyStock(VariantChanges::pseIdOf($change->target), $change->before, $change->after);
    }
}
