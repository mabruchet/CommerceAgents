<?php

declare(strict_types=1);

namespace CommerceAgents\Agent\Proactive\Scenario;

use CommerceAgents\Agent\Proactive\ProactiveMessage;
use CommerceAgents\Agent\Proactive\ProactiveScenarioResolverInterface;
use CommerceAgents\Agent\Proactive\ProactiveSignal;
use CommerceAgents\Agent\Tool\ToolContext;
use CommerceAgents\CommerceAgents;
use CommerceAgents\Service\Locale\AssistantLocaleResolver;
use CommerceAgents\Service\ProactiveLocale;
use CommerceAgents\Tool\Shopping\Gateway\CartGatewayInterface;
use CommerceAgents\Tool\Shopping\Gateway\CatalogGatewayInterface;
use CommerceAgents\Tool\Shopping\Gateway\PolicyGatewayInterface;
use Thelia\Core\Translation\Translator;

/**
 * Plan MYO-236 scenario 3: the visitor spent too long on a product page, or
 * opened the cart repeatedly without checking out. Real stock comes from
 * CatalogGatewayInterface (the same gateway GetProductDetailsTool uses), and
 * the shipping/returns reassurance only appears when the store actually has
 * policy content configured — nothing here is invented.
 *
 * Only the signal (a product id the page itself declared) and the session's
 * own cart are read: never the visitor's order history or profile. A signal
 * that names no product comes from repeated cart visits, so it needs a
 * non-empty cart: an empty cart is not hesitation about anything.
 */
final readonly class HesitationScenarioResolver implements ProactiveScenarioResolverInterface
{
    public const SIGNAL_TYPE = 'hesitation';

    public function __construct(
        private CatalogGatewayInterface $catalogGateway,
        private PolicyGatewayInterface $policyGateway,
        private AssistantLocaleResolver $localeResolver,
        private CartGatewayInterface $cartGateway,
        private Translator $translator,
    ) {
    }

    public function resolve(ProactiveSignal $signal, ToolContext $context): ?ProactiveMessage
    {
        if ($signal->type !== self::SIGNAL_TYPE) {
            return null;
        }

        if (!$this->namesAProduct($signal->context['product_id'] ?? null) && !$this->cartHasItems($context)) {
            return null;
        }

        $stock = $this->realStock($signal->context['product_id'] ?? null, $context);
        $hasPolicies = $this->policyGateway->getPolicies($context->locale) !== [];
        $locale = ProactiveLocale::catalogueLocale($context->locale, $this->localeResolver->siteDefault());

        return new ProactiveMessage($this->compose($stock, $hasPolicies, $locale));
    }

    private function namesAProduct(mixed $rawProductId): bool
    {
        return (\is_int($rawProductId) || \is_string($rawProductId)) && (int) $rawProductId > 0;
    }

    private function cartHasItems(ToolContext $context): bool
    {
        return (int) ($this->cartGateway->getCart($context)['itemCount'] ?? 0) > 0;
    }

    private function realStock(mixed $rawProductId, ToolContext $context): ?int
    {
        if (!\is_int($rawProductId) && !\is_string($rawProductId)) {
            return null;
        }

        $productId = (int) $rawProductId;
        if ($productId <= 0) {
            return null;
        }

        $product = $this->catalogGateway->getProductDetails($productId, $context);
        if ($product === null) {
            return null;
        }

        $pses = $product['pses'] ?? [];
        if ($pses === []) {
            return null;
        }

        $total = 0;
        foreach ($pses as $pse) {
            $total += max(0, (int) ($pse['stock'] ?? 0));
        }

        return $total;
    }

    private function compose(?int $stock, bool $hasPolicies, string $locale): string
    {
        $parts = [$this->say($stock !== null ? 'Still thinking it over?' : 'Any question about this product?', [], $locale)];

        if ($stock !== null) {
            $parts[] = $this->say('There are %count% left in stock.', ['%count%' => $stock], $locale);
        }

        if ($hasPolicies) {
            $parts[] = $this->say('Shipping is tracked and returns are easy if needed.', [], $locale);
        } elseif ($stock === null) {
            $parts[] = $this->say('Feel free to ask me your questions.', [], $locale);
        }

        return implode(' ', $parts);
    }

    /**
     * @param array<string, int|string> $parameters
     */
    private function say(string $text, array $parameters, string $locale): string
    {
        return $this->translator->trans($text, $parameters, CommerceAgents::DOMAIN_NAME, $locale);
    }
}
