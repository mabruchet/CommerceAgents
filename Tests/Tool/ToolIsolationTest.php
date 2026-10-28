<?php

declare(strict_types=1);

namespace CommerceAgents\Tests\Tool;

use CommerceAgents\Agent\Tool\RegistryToolCapabilities;
use CommerceAgents\Agent\Tool\ToolContext;
use CommerceAgents\Agent\Tool\ToolRegistry;
use CommerceAgents\Agent\Tool\ToolInterface;
use CommerceAgents\Tool\Shopping\AddToCartTool;
use CommerceAgents\Tool\Shopping\GetCartTool;
use CommerceAgents\Tool\Shopping\GetMyProfileTool;
use CommerceAgents\Tool\Shopping\GetOrdersTool;
use CommerceAgents\Tool\Shopping\PrepareCheckoutTool;
use CommerceAgents\Tool\Shopping\SuggestApplicableCouponsTool;
use Thelia\Test\IntegrationTestCase;
use Thelia\Domain\Ai\Tool\AsAiTool;

/**
 * What stays in the registry of the module is the visitor tools; the tools of the registry of the core, the writes
 * included, are not in it, so they can only be called through the core, where the approval stands.
 */
class ToolIsolationTest extends IntegrationTestCase
{
    private function registry(): ToolRegistry
    {
        return $this->getService(ToolRegistry::class);
    }

    public function testTheLocalRegistryOffersTheVisitorToolsOnly(): void
    {
        $names = array_column($this->registry()->getToolSpecs(new ToolContext(isAdmin: true, agentDefinitionId: 7, capabilities: array_values(array_unique(RegistryToolCapabilities::BY_TOOL)))), 'name');

        $this->assertSame([], array_intersect($names, array_keys(RegistryToolCapabilities::BY_TOOL)));
        foreach ($names as $name) {
            $this->assertContains($name, ['get_orders', 'add_to_cart', 'get_cart', 'suggest_applicable_coupons', 'prepare_checkout', 'get_my_profile']);
        }
    }

    /**
     * Subscribing an address is an action with an effect outside the session (a mail goes out, a row is written)
     * that a hostile page text could trigger: it only happens after the click of the visitor on the opt-in card.
     */
    public function testTheNewsletterSubscriptionIsNotAToolOfTheChat(): void
    {
        $names = array_column($this->registry()->getToolSpecs(new ToolContext(isAdmin: false, customerId: 1)), 'name');

        $this->assertNotContains('subscribe_to_newsletter', $names);
        $this->assertFalse($this->registry()->has('subscribe_to_newsletter'));
    }

    public function testNoToolOfTheRegistryOfTheCoreCanBeExecutedByTheLocalRegistry(): void
    {
        foreach (array_keys(RegistryToolCapabilities::BY_TOOL) as $name) {
            $this->assertFalse($this->registry()->has($name), $name);
        }
    }

    /**
     * @return iterable<string, array{class-string}>
     */
    public static function localTools(): iterable
    {
        foreach ([AddToCartTool::class, GetCartTool::class, SuggestApplicableCouponsTool::class, PrepareCheckoutTool::class, GetMyProfileTool::class, GetOrdersTool::class] as $class) {
            yield $class => [$class];
        }
    }

    /**
     * The tools carried by the visitor himself (cart, newsletter, own account and orders) run with his real session:
     * they stay out of the registry of the core, so no external client and no administrator offer can reach them.
     *
     * @param class-string $class
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('localTools')]
    public function testALocalToolIsNotDeclaredToTheRegistryOfTheCore(string $class): void
    {
        $reflection = new \ReflectionClass($class);

        $this->assertSame([], $reflection->getAttributes(AsAiTool::class));
        $this->assertTrue($reflection->implementsInterface(ToolInterface::class));
    }
}
