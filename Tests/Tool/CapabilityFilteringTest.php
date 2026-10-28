<?php

declare(strict_types=1);

namespace CommerceAgents\Tests\Tool;

use CommerceAgents\Agent\Tool\Capability;
use CommerceAgents\Agent\Tool\RegistryToolCapabilities;
use CommerceAgents\Agent\Tool\ToolContext;
use CommerceAgents\Agent\Tool\ToolException;
use CommerceAgents\Agent\Tool\ToolRegistry;
use CommerceAgents\Tests\Tool\Admin\FakeStagingGateway;
use CommerceAgents\Tool\Admin\ApplyCouponTool;
use CommerceAgents\Tool\Admin\UpdatePriceTool;
use PHPUnit\Framework\TestCase;
use Thelia\Domain\Ai\Tool\AsAiTool;

/**
 * An agent definition only ever gets the tools whose capability it was granted (plan MYO-226 §3.4): the local
 * tools through the registry of the module, the tools of the registry of the core through the names the runtime
 * passes as the only ones to offer.
 */
class CapabilityFilteringTest extends TestCase
{
    private function localRegistry(): ToolRegistry
    {
        return new ToolRegistry([
            new UpdatePriceTool(new FakeStagingGateway()),
            new ApplyCouponTool(new FakeStagingGateway()),
        ]);
    }

    private function agentContext(array $capabilities): ToolContext
    {
        return new ToolContext(isAdmin: true, agentDefinitionId: 7, capabilities: $capabilities);
    }

    public function testAgentOnlySeesLocalToolsOfItsGrantedCapabilities(): void
    {
        $specs = $this->localRegistry()->getToolSpecs($this->agentContext([Capability::PRICING_WRITE]));

        $this->assertSame(['update_price'], array_column($specs, 'name'));
    }

    public function testAgentWithoutCapabilitiesSeesNothing(): void
    {
        $this->assertSame([], $this->localRegistry()->getToolSpecs($this->agentContext([])));
        $this->assertSame([], RegistryToolCapabilities::namesFor([]));
    }

    public function testExecutingANonGrantedLocalToolIsDenied(): void
    {
        $this->expectException(ToolException::class);
        $this->expectExceptionMessage('not allowed');

        $this->localRegistry()->execute('update_price', ['pse_id' => 1, 'new_price' => 10.0], $this->agentContext([Capability::ORDERS_READ]));
    }

    public function testApplyCouponRequiresOrdersWriteAndIsDeniedWithoutIt(): void
    {
        $this->expectException(ToolException::class);
        $this->expectExceptionMessage('not allowed');

        $this->localRegistry()->execute(
            'apply_coupon_to_order',
            ['order_id' => 1, 'coupon_code' => 'PROMO10'],
            $this->agentContext([Capability::ORDERS_READ, Capability::CUSTOMER_PROFILE_READ]),
        );
    }

    public function testCapabilitiesNarrowTheOfferOfTheRegistryToTheirTools(): void
    {
        $this->assertSame(['commerceagents_get_analytics', 'commerceagents_get_sales_velocity', 'commerceagents_get_campaigns'], RegistryToolCapabilities::namesFor([Capability::ANALYTICS_READ]));
        $this->assertSame(['commerceagents_get_customer_profile'], RegistryToolCapabilities::namesFor([Capability::CUSTOMER_PROFILE_READ]));
        $this->assertSame(['commerceagents_get_customer_orders'], RegistryToolCapabilities::namesFor([Capability::ORDERS_READ]));
        $this->assertSame([], RegistryToolCapabilities::namesFor([Capability::PRICING_WRITE]), 'a write capability opens no tool of the registry');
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
