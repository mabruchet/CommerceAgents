<?php

declare(strict_types=1);

namespace CommerceAgents\Tool\Admin;

use CommerceAgents\Service\Merchant\VariantChanges;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Domain\Ai\Tool\AiApprovedChange;
use Thelia\Domain\Ai\Tool\AiChangeProposal;
use Thelia\Domain\Ai\Tool\AiToolContext;
use Thelia\Domain\Ai\Tool\AiWriteToolInterface;
use Thelia\Domain\Ai\Tool\AsAiTool;
use Thelia\Domain\Ai\Tool\Exception\AiToolFailedException;

#[AsAiTool(
    name: 'commerceagents_update_stock',
    description: 'Proposes a new stock quantity for one product variant. '
        .'Nothing is modified until an administrator approves it. '
        .'Use pse_id from commerceagents_get_inventory or commerceagents_get_pricing.',
    resource: AdminResources::PRODUCT,
    access: AccessManager::UPDATE,
)]
final readonly class UpdateStockTool implements AiWriteToolInterface
{
    public function __construct(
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
                'new_quantity' => ['type' => 'number', 'minimum' => 0, 'description' => 'New stock quantity (0 or more)'],
            ],
            'required' => ['pse_id', 'new_quantity'],
        ];
    }

    public function propose(array $arguments, AiToolContext $context): AiChangeProposal
    {
        $pseId = (int) $arguments['pse_id'];
        $current = $this->variants->stock($pseId) ?? throw new AiToolFailedException('Variant not found.');
        $quantity = (float) $arguments['new_quantity'];

        if (abs($quantity - $current['quantity']) < 0.001) {
            throw new AiToolFailedException('The variant already has this stock.');
        }

        return new AiChangeProposal(
            VariantChanges::target($pseId),
            \sprintf('Stock of %s: %s → %s', $current['pseRef'], $current['quantity'], $quantity),
            ['quantity' => $current['quantity'], 'pseRef' => $current['pseRef']],
            ['quantity' => $quantity, 'pseRef' => $current['pseRef']],
        );
    }

    public function apply(AiApprovedChange $change): void
    {
        $this->variants->applyStock(VariantChanges::pseIdOf($change->target), $change->before, $change->after);
    }
}
