<?php

declare(strict_types=1);

namespace CommerceAgents\Service;

use CommerceAgents\CommerceAgents;

/**
 * Module settings. The AI connection, the models and the budgets are the core's
 * (AI settings of Thelia); what is left here is the behaviour of the assistants.
 */
final readonly class AgentConfigService
{
    public function getAssistantName(): string
    {
        return (string) CommerceAgents::getConfigValue('assistant_name', 'Alex');
    }

    public function isFrontChatEnabled(): bool
    {
        return (bool) CommerceAgents::getConfigValue('enable_front_chat', true);
    }

    public function isCartEnabled(): bool
    {
        return (bool) CommerceAgents::getConfigValue('enable_cart', true);
    }

    public function isCheckoutEnabled(): bool
    {
        return (bool) CommerceAgents::getConfigValue('enable_checkout', true);
    }

    public function areOrdersEnabled(): bool
    {
        return (bool) CommerceAgents::getConfigValue('enable_orders', true);
    }

    /**
     * Max proactive solicitations per widget session (plan MYO-236,
     * ProactiveGuard). Lowered from 3 to 2 (MYO-475): with the newsletter
     * opt-in scenario now competing with the coupon/welcome/low-stock ones
     * for the same budget, 3 unsolicited prompts in one session reads as
     * pushy rather than helpful.
     */
    public function getMaxProactivePrompts(): int
    {
        return max(0, (int) CommerceAgents::getConfigValue('max_proactive_prompts', 2));
    }

    public function setMaxProactivePrompts(int $maxProactivePrompts): void
    {
        CommerceAgents::setConfigValue('max_proactive_prompts', (string) max(0, $maxProactivePrompts));
    }

    /**
     * MYO-475/MYO-471 T7: the resolver itself ships in the same commit as
     * the rest of the backend, but the scenario stays off by default. The
     * démo decision (2026-09-21 21:40, comment on MYO-471) is a firm repli:
     * this scenario must NOT fire during démo prep or the 22/09 démo itself.
     * Because it is registered with a higher tag priority than
     * CartCouponScenarioResolver (F2/F3), an enabled-by-default resolver
     * would have silently preempted F2/F3 (and the F1 repli's add_to_cart
     * traffic) on any shared environment the moment this module version is
     * deployed — which is exactly what must not happen tonight. Flip this on
     * once the démo has happened and T7 is scheduled for real delivery.
     */
    public function isNewsletterOptinScenarioEnabled(): bool
    {
        return (bool) CommerceAgents::getConfigValue('enable_newsletter_optin_scenario', false);
    }

    public function setNewsletterOptinScenarioEnabled(bool $enabled): void
    {
        CommerceAgents::setConfigValue('enable_newsletter_optin_scenario', $enabled ? '1' : '0');
    }

    /**
     * MYO-475: the getMaxProactivePrompts() fallback moved from 3 to 2, but
     * an already-initialized install may have that old default persisted as
     * a real config row (any save of the config page writes whatever value
     * was on screen) — a row beats the in-code fallback, so lowering the
     * fallback alone would not change anything for it. Only a row still
     * exactly at the old default is touched; anything else is left alone.
     */
    public function reseedMaxProactivePromptsDefaultDownTo2(): void
    {
        if (CommerceAgents::getConfigValue('max_proactive_prompts', null) === '3') {
            $this->setMaxProactivePrompts(2);
        }
    }

    /**
     * Real stock level (per variant) under which scenario 5 (MYO-236 lot 4)
     * warns the visitor a product is running low.
     */
    public function getLowStockThreshold(): int
    {
        return max(1, (int) CommerceAgents::getConfigValue('low_stock_threshold', 5));
    }

    public function setLowStockThreshold(int $lowStockThreshold): void
    {
        CommerceAgents::setConfigValue('low_stock_threshold', (string) max(1, $lowStockThreshold));
    }

    /**
     * @return int[] content ids holding the store policies (terms, shipping, returns)
     */
    public function getPolicyContentIds(): array
    {
        $raw = trim((string) CommerceAgents::getConfigValue('policy_content_ids', ''));
        if ($raw === '') {
            return [];
        }

        return array_values(array_filter(array_map('intval', explode(',', $raw))));
    }
}
