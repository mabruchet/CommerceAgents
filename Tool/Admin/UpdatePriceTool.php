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
    name: 'commerceagents_update_price',
    description: 'Proposes a new pre-tax price for one product variant, in the store default currency. '
        .'Nothing is modified until an administrator approves it. '
        .'Use pse_id from commerceagents_get_pricing. Prices are decimal strings like "14.90".',
    resource: AdminResources::PRODUCT,
    access: AccessManager::UPDATE,
)]
final readonly class UpdatePriceTool implements AiWriteToolInterface
{
    public function __construct(
        private VariantChanges $variants,
    ) {
    }

    public function inputSchema(): array
    {
        $decimal = ['type' => 'string', 'pattern' => '^[0-9]{1,10}(\\.[0-9]{1,6})?$'];

        return [
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => [
                'pse_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Variant id as returned by commerceagents_get_pricing'],
                'new_price' => $decimal + ['description' => 'New pre-tax price in the store default currency, as a decimal string'],
                'new_promo_price' => $decimal + ['description' => 'New pre-tax promo price (unchanged if omitted), as a decimal string'],
            ],
            'required' => ['pse_id', 'new_price'],
        ];
    }

    public function propose(array $arguments, AiToolContext $context): AiChangeProposal
    {
        $pseId = (int) $arguments['pse_id'];
        $current = $this->variants->price($pseId) ?? throw new AiToolFailedException('Variant not found, or it has no price in the default currency.');

        $price = VariantChanges::normalize((string) $arguments['new_price']);
        $promoPrice = isset($arguments['new_promo_price']) ? VariantChanges::normalize((string) $arguments['new_promo_price']) : $current['promoPrice'];

        if (VariantChanges::normalize('0') === $price) {
            throw new AiToolFailedException('new_price must be greater than zero.');
        }

        if (isset($arguments['new_promo_price']) && VariantChanges::normalize('0') === $promoPrice) {
            throw new AiToolFailedException('new_promo_price must be greater than zero.');
        }

        if ($price === $current['price'] && $promoPrice === $current['promoPrice']) {
            throw new AiToolFailedException('The variant already has this price.');
        }

        $summary = \sprintf('Price of %s: %s → %s %s excl. tax', $current['pseRef'], $current['price'], $price, $current['currency']);
        if ($promoPrice !== $current['promoPrice']) {
            $summary .= \sprintf(' (promo price %s → %s)', $current['promoPrice'], $promoPrice);
        }

        return new AiChangeProposal(
            VariantChanges::target($pseId),
            $summary,
            ['price' => $current['price'], 'promoPrice' => $current['promoPrice'], 'promo' => $current['promo'], 'pseRef' => $current['pseRef']],
            ['price' => $price, 'promoPrice' => $promoPrice, 'promo' => $current['promo'], 'pseRef' => $current['pseRef']],
        );
    }

    public function apply(AiApprovedChange $change): void
    {
        $this->variants->applyPrice(VariantChanges::pseIdOf($change->target), $change->before, $change->after);
    }
}
