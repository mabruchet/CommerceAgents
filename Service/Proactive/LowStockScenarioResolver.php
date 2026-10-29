<?php

declare(strict_types=1);

namespace CommerceAgents\Service\Proactive;

use CommerceAgents\Agent\Proactive\ProactiveMessage;
use CommerceAgents\Agent\Proactive\ProactiveScenarioResolverInterface;
use CommerceAgents\Agent\Proactive\ProactiveSignal;
use CommerceAgents\Agent\Tool\ToolContext;
use CommerceAgents\CommerceAgents;
use CommerceAgents\Tool\Shopping\Gateway\CartGatewayInterface;
use CommerceAgents\Tool\Shopping\Gateway\CatalogGatewayInterface;
use Thelia\Core\Translation\Translator;

/**
 * Scenario 5: on a product page whose real stock is
 * below the BO-configurable threshold, tell the visitor the exact
 * remaining count of the whole product (all variants added up: a count read
 * on one variant and worded for the product would be a false scarcity claim),
 * read from GetProductDetailsTool's own data source
 * (CatalogGatewayInterface::getProductDetails) at the moment of the signal,
 * never cached or guessed. Skips a product already in the cart.
 * ProactiveGuard's per-session scenario dedupe already gives "do not repeat
 * on the same visit" for free.
 */
final readonly class LowStockScenarioResolver implements ProactiveScenarioResolverInterface
{
    public const SIGNAL_TYPE = 'low_stock_viewed';

    public function __construct(
        private CatalogGatewayInterface $catalogGateway,
        private CartGatewayInterface $cartGateway,
        private int $lowStockThreshold,
        private Translator $translator,
    ) {
    }

    public function resolve(ProactiveSignal $signal, ToolContext $context): ?ProactiveMessage
    {
        if ($signal->type !== self::SIGNAL_TYPE) {
            return null;
        }

        $productId = isset($signal->context['product_id']) ? (int) $signal->context['product_id'] : null;
        if ($productId === null || $productId <= 0 || $this->isInCart($productId, $context)) {
            return null;
        }

        $product = $this->catalogGateway->getProductDetails($productId, $context);
        if ($product === null) {
            return null;
        }

        $stock = $this->totalRealStock($product);
        if ($stock <= 0 || $stock >= $this->lowStockThreshold) {
            return null;
        }

        $parameters = ['%count%' => $stock, '%title%' => $product['title']];

        return new ProactiveMessage(
            message: $this->translator->trans('There are %count% left in stock for %title%.', $parameters, CommerceAgents::DOMAIN_NAME, $context->locale),
            productId: $productId,
            productTitle: $product['title'],
            productUrl: $product['url'] ?? null,
            productImageUrl: $product['imageUrl'] ?? null,
            productInStock: true,
            productStockLabel: $this->translator->trans('In stock: %count%', $parameters, CommerceAgents::DOMAIN_NAME, $context->locale),
        );
    }

    private function isInCart(int $productId, ToolContext $context): bool
    {
        foreach ($this->cartGateway->getCart($context)['items'] ?? [] as $item) {
            if ((int) ($item['productId'] ?? 0) === $productId) {
                return true;
            }
        }

        return false;
    }

    /**
     * Sum of the positive stock of every variant: the only figure that is true of the product as a whole.
     *
     * @param array{pses?: list<array{stock?: float|int, ...}>, ...} $product a product as returned by CatalogGatewayInterface::getProductDetails()
     */
    private function totalRealStock(array $product): int
    {
        $total = 0;
        foreach ($product['pses'] ?? [] as $pse) {
            $total += max(0, (int) ($pse['stock'] ?? 0));
        }

        return $total;
    }
}
