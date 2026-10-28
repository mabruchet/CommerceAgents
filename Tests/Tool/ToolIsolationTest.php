<?php

declare(strict_types=1);

namespace CommerceAgents\Tests\Tool;

use CommerceAgents\Agent\Tool\RegistryToolCapabilities;
use CommerceAgents\Agent\Tool\ToolContext;
use CommerceAgents\Agent\Tool\ToolException;
use CommerceAgents\Agent\Tool\ToolRegistry;
use CommerceAgents\Tests\Tool\Admin\FakeStagingGateway;
use CommerceAgents\Tool\Admin\UpdatePriceTool;
use CommerceAgents\Agent\Tool\ToolInterface;
use CommerceAgents\Tool\Shopping\AddToCartTool;
use CommerceAgents\Tool\Shopping\GetCartTool;
use CommerceAgents\Tool\Shopping\GetMyProfileTool;
use CommerceAgents\Tool\Shopping\GetOrdersTool;
use CommerceAgents\Tool\Shopping\PrepareCheckoutTool;
use CommerceAgents\Tool\Shopping\SubscribeToNewsletterTool;
use CommerceAgents\Tool\Shopping\SuggestApplicableCouponsTool;
use PHPUnit\Framework\TestCase;
use Thelia\Domain\Ai\Tool\AsAiTool;

/**
 * What stays in the registry of the module is the local tools and the write tools waiting for the approval of
 * the core; the tools of the registry of the core are not in it, so they can only be called through the core.
 */
class ToolIsolationTest extends TestCase
{
    private function registry(): ToolRegistry
    {
        return new ToolRegistry([new UpdatePriceTool(new FakeStagingGateway())]);
    }

    public function testAnAdminWriteToolIsNeverOfferedToAVisitorContext(): void
    {
        $this->assertSame([], $this->registry()->getToolSpecs(new ToolContext(isAdmin: false, customerId: 42)));
    }

    public function testAdminWriteToolExecutionDeniedForFrontContext(): void
    {
        $this->expectException(ToolException::class);
        $this->registry()->execute('update_price', ['pse_id' => 1, 'new_price' => 3.0], new ToolContext(isAdmin: false, customerId: 42));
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
        foreach ([AddToCartTool::class, GetCartTool::class, SuggestApplicableCouponsTool::class, PrepareCheckoutTool::class, SubscribeToNewsletterTool::class, GetMyProfileTool::class, GetOrdersTool::class] as $class) {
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
