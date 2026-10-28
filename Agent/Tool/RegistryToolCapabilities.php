<?php

declare(strict_types=1);

namespace CommerceAgents\Agent\Tool;

/**
 * The capability an agent definition must hold for each tool the module declares to the AI tool registry of the
 * core. The registry decides who may be offered a tool (audience and rights of the actor); the capabilities of a
 * definition only narrow that offer, so an agent never gets more than its administrator could do.
 */
final class RegistryToolCapabilities
{
    public const BY_TOOL = [
        'commerceagents_get_inventory' => Capability::CATALOG_READ,
        'commerceagents_get_pricing' => Capability::CATALOG_READ,
        'commerceagents_get_listings' => Capability::CATALOG_READ,
        'commerceagents_get_analytics' => Capability::ANALYTICS_READ,
        'commerceagents_get_sales_velocity' => Capability::ANALYTICS_READ,
        'commerceagents_get_campaigns' => Capability::ANALYTICS_READ,
        'commerceagents_get_customer_orders' => Capability::ORDERS_READ,
        'commerceagents_get_customer_profile' => Capability::CUSTOMER_PROFILE_READ,
        'commerceagents_get_product_reviews' => Capability::REVIEWS_READ,
        'commerceagents_get_admin_pages' => Capability::CONTENT_READ,
        'commerceagents_open_admin_page' => Capability::CONTENT_READ,
        'commerceagents_search_products' => Capability::CATALOG_READ,
        'commerceagents_get_categories' => Capability::CATALOG_READ,
        'commerceagents_get_policies' => Capability::CONTENT_READ,
        'commerceagents_get_site_pages' => Capability::CONTENT_READ,
        'commerceagents_get_product_details' => Capability::CATALOG_READ,
        'commerceagents_open_page' => Capability::CONTENT_READ,
        'commerceagents_update_price' => Capability::PRICING_WRITE,
        'commerceagents_update_stock' => Capability::INVENTORY_WRITE,
        'commerceagents_propose_restock' => Capability::INVENTORY_WRITE,
        'commerceagents_apply_coupon_to_order' => Capability::ORDERS_WRITE,
        'commerceagents_draft_review_reply' => Capability::REVIEWS_WRITE,
        'commerceagents_send_email_to_customer' => Capability::CUSTOMER_PROFILE_READ,
        'commerceagents_send_to_channel' => Capability::CHANNELS_SEND,
    ];

    /** Offered to the scheduled and triggered agents only: the channels are the ones of an agent definition. */
    public const AGENT_ONLY = ['commerceagents_send_to_channel'];

    private function __construct()
    {
    }

    /**
     * @param list<string>|null $capabilities null for the historical chat contexts: no narrowing
     *
     * @return list<string>|null the names to pass to the registry as the only ones, null for no narrowing
     */
    public static function namesFor(?array $capabilities): ?array
    {
        if (null === $capabilities) {
            return null;
        }

        return array_keys(array_filter(self::BY_TOOL, static fn (string $capability): bool => \in_array($capability, $capabilities, true)));
    }

    public static function isRegistryTool(string $name): bool
    {
        return isset(self::BY_TOOL[$name]);
    }
}
