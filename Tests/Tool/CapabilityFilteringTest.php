<?php

declare(strict_types=1);

namespace CommerceAgents\Tests\Tool;

use CommerceAgents\Agent\Tool\Capability;
use CommerceAgents\Agent\Tool\RegistryToolCapabilities;
use PHPUnit\Framework\TestCase;
use Thelia\Domain\Ai\Tool\AsAiTool;

/**
 * An agent definition only ever gets the tools whose capability it was granted (plan MYO-226 §3.4): the tools of
 * the registry of the core through the names the runtime passes as the only ones to offer.
 */
class CapabilityFilteringTest extends TestCase
{
    public function testAnAgentGrantedNothingIsOfferedNothing(): void
    {
        $this->assertSame([], RegistryToolCapabilities::namesFor([]));
    }

    public function testCapabilitiesNarrowTheOfferOfTheRegistryToTheirTools(): void
    {
        $this->assertSame(['commerceagents_get_analytics', 'commerceagents_get_sales_velocity', 'commerceagents_get_campaigns'], RegistryToolCapabilities::namesFor([Capability::ANALYTICS_READ]));
        $this->assertSame(['commerceagents_get_customer_profile', 'commerceagents_send_email_to_customer'], RegistryToolCapabilities::namesFor([Capability::CUSTOMER_PROFILE_READ]));
        $this->assertSame(['commerceagents_get_customer_orders'], RegistryToolCapabilities::namesFor([Capability::ORDERS_READ]));
        $this->assertSame(['commerceagents_update_price'], RegistryToolCapabilities::namesFor([Capability::PRICING_WRITE]));
        $this->assertSame(['commerceagents_update_stock', 'commerceagents_propose_restock'], RegistryToolCapabilities::namesFor([Capability::INVENTORY_WRITE]));
        $this->assertSame(['commerceagents_apply_coupon_to_order'], RegistryToolCapabilities::namesFor([Capability::ORDERS_WRITE]));
        $this->assertSame(['commerceagents_draft_review_reply'], RegistryToolCapabilities::namesFor([Capability::REVIEWS_WRITE]));
        $this->assertSame(['commerceagents_send_to_channel'], RegistryToolCapabilities::namesFor([Capability::CHANNELS_SEND]));
    }

    public function testNoCapabilityListMeansNoNarrowing(): void
    {
        $this->assertNull(RegistryToolCapabilities::namesFor(null));
    }

    public function testEveryToolTheModuleDeclaresToTheRegistryHasACapability(): void
    {
        $declared = [];
        $root = \dirname(__DIR__, 2);
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root.'/Tool', \FilesystemIterator::SKIP_DOTS)) as $file) {
            if (!str_ends_with($file->getFilename(), 'Tool.php')) {
                continue;
            }
            $class = 'CommerceAgents\\'.str_replace('/', '\\', substr($file->getPathname(), \strlen($root) + 1, -4));
            $attributes = (new \ReflectionClass($class))->getAttributes(AsAiTool::class);
            if ([] !== $attributes) {
                $declared[] = $attributes[0]->newInstance()->name;
            }
        }
        sort($declared);
        $mapped = array_keys(RegistryToolCapabilities::BY_TOOL);
        sort($mapped);

        $this->assertSame($mapped, $declared);
    }
}
