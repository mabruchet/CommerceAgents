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
use CommerceAgents\Tool\Shopping\Gateway\PolicyGatewayInterface;
use Thelia\Core\Translation\Translator;

/**
 * Plan MYO-236 scenario 4: the cart has been sitting non-empty and idle
 * since the last addition, within the same session. The cart is read live
 * from CartGatewayInterface — if it is empty by the time this resolves
 * (removed, or already checked out), there is nothing to reassure the
 * visitor about, and no message is sent.
 *
 * No coupon code is attached here: "un coupon panier abandonné" needs the
 * eligibility check the coupon tool of MYO-247 (Lot 2, in progress alongside
 * this lot) delivers. Wiring the promo-code half of scenario 4 to that tool
 * is left to whichever lot lands it, rather than re-deriving Thelia's coupon
 * condition matching here and risking two divergent implementations.
 */
final readonly class AbandonedCartScenarioResolver implements ProactiveScenarioResolverInterface
{
    public const SIGNAL_TYPE = 'cart_abandoned_session';

    public function __construct(
        private CartGatewayInterface $cartGateway,
        private PolicyGatewayInterface $policyGateway,
        private AssistantLocaleResolver $localeResolver,
        private Translator $translator,
    ) {
    }

    public function resolve(ProactiveSignal $signal, ToolContext $context): ?ProactiveMessage
    {
        if ($signal->type !== self::SIGNAL_TYPE) {
            return null;
        }

        $cart = $this->cartGateway->getCart($context);
        $itemCount = (int) ($cart['itemCount'] ?? 0);
        if ($itemCount <= 0) {
            return null;
        }

        $hasPolicies = $this->policyGateway->getPolicies($context->locale) !== [];
        $locale = ProactiveLocale::catalogueLocale($context->locale, $this->localeResolver->siteDefault());

        return new ProactiveMessage($this->compose($itemCount, $hasPolicies, $locale));
    }

    private function compose(int $itemCount, bool $hasPolicies, string $locale): string
    {
        $parts = [$this->say('Your cart is still waiting for you (%count% item(s)).', ['%count%' => $itemCount], $locale)];

        if ($hasPolicies) {
            $parts[] = $this->say('Shipping is tracked and returns are easy if needed.', [], $locale);
        }

        $parts[] = $this->say("You can complete your order whenever you're ready.", [], $locale);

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
