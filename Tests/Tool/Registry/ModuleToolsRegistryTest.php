<?php

declare(strict_types=1);

namespace CommerceAgents\Tests\Tool\Registry;

use CommerceAgents\Agent\AgentRuntime;
use CommerceAgents\Agent\History\LlmMessage;
use CommerceAgents\Agent\Tool\RegistryToolCapabilities;
use CommerceAgents\Agent\Tool\ToolContext;
use CommerceAgents\Agent\Tool\ToolRegistry;
use CommerceAgents\Tests\Support\FakeActorResolver;
use CommerceAgents\Tests\Support\FakeAiGateway;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Domain\Ai\AiActor;
use Thelia\Domain\Ai\AiToolCall;
use Thelia\Domain\Ai\Tool\AiToolCallStatus;
use Thelia\Domain\Ai\Tool\AiToolContext;
use Thelia\Domain\Ai\Tool\AiToolRegistryInterface;
use Thelia\Model\AiToolCallLogQuery;
use Thelia\Test\IntegrationTestCase;

/**
 * The tools of the module as the real registry of the core sees them: who is offered which tool, who is not, and
 * what a call through the registry does. The registry is the one of the booted kernel, the tools are the ones the
 * container discovered on their attribute.
 */
final class ModuleToolsRegistryTest extends IntegrationTestCase
{
    private const ADMIN_TOOLS = [
        'commerceagents_apply_coupon_to_order',
        'commerceagents_draft_review_reply',
        'commerceagents_get_admin_pages',
        'commerceagents_get_analytics',
        'commerceagents_get_campaigns',
        'commerceagents_get_customer_orders',
        'commerceagents_get_customer_profile',
        'commerceagents_get_inventory',
        'commerceagents_get_listings',
        'commerceagents_get_pricing',
        'commerceagents_get_product_reviews',
        'commerceagents_get_sales_velocity',
        'commerceagents_open_admin_page',
        'commerceagents_propose_restock',
        'commerceagents_send_email_to_customer',
        'commerceagents_send_to_channel',
        'commerceagents_update_price',
        'commerceagents_update_stock',
    ];

    private const PUBLIC_TOOLS = [
        'commerceagents_get_categories',
        'commerceagents_get_policies',
        'commerceagents_get_product_details',
        'commerceagents_get_site_pages',
        'commerceagents_open_page',
        'commerceagents_search_products',
    ];

    private function registry(): AiToolRegistryInterface
    {
        return self::getContainer()->get(AiToolRegistryInterface::class);
    }

    /**
     * @return list<string> the tools of the module the registry offers to this context
     */
    private function offered(AiToolContext $context): array
    {
        $names = array_map(static fn ($definition): string => $definition->name, $this->registry()->offer($context)->definitions);
        $names = array_values(array_filter($names, static fn (string $name): bool => str_starts_with($name, 'commerceagents_')));
        sort($names);

        return $names;
    }

    public function testTheModuleDeclaresExactlyTheToolsOfItsMap(): void
    {
        $declared = array_map(static fn ($descriptor): string => $descriptor->name, $this->registry()->describe());
        $declared = array_values(array_filter($declared, static fn (string $name): bool => str_starts_with($name, 'commerceagents_')));
        sort($declared);
        $expected = array_keys(RegistryToolCapabilities::BY_TOOL);
        sort($expected);

        self::assertSame($expected, $declared);
        $audiences = [...self::ADMIN_TOOLS, ...self::PUBLIC_TOOLS];
        sort($audiences);
        self::assertSame($expected, $audiences, 'every tool of the module is expected for exactly one audience');
    }

    public function testNoLocalToolOfTheVisitorIsInTheRegistry(): void
    {
        $names = array_map(static fn ($descriptor): string => $descriptor->name, $this->registry()->describe());

        foreach (['add_to_cart', 'get_cart', 'suggest_applicable_coupons', 'prepare_checkout', 'subscribe_to_newsletter', 'get_my_profile', 'get_orders'] as $local) {
            self::assertNotContains($local, $names);
            self::assertNotContains('commerceagents_'.$local, $names);
        }
    }

    public function testTheNavigationToolsAreKeptAwayFromExternalClients(): void
    {
        $mcp = [];
        foreach ($this->registry()->describe() as $descriptor) {
            if (str_starts_with($descriptor->name, 'commerceagents_')) {
                $mcp[$descriptor->name] = $descriptor->mcp;
            }
        }

        self::assertFalse($mcp['commerceagents_open_page']);
        self::assertFalse($mcp['commerceagents_open_admin_page']);
        self::assertFalse($mcp['commerceagents_send_to_channel'], 'it needs the run of an agent: an external client has none');
        self::assertSame([], array_keys(array_filter($mcp, static fn (bool $exposed, string $name): bool => !$exposed && !\in_array($name, ['commerceagents_open_page', 'commerceagents_open_admin_page', 'commerceagents_send_to_channel'], true), \ARRAY_FILTER_USE_BOTH)));
    }

    public function testASuperAdministratorOnTheMerchantUsageIsOfferedTheAdministratorToolsOnly(): void
    {
        $admin = $this->createFixtureFactory()->admin();

        $names = $this->offered(new AiToolContext(AiActor::admin($admin->getId()), AgentRuntime::MERCHANT_USAGE));

        self::assertSame(self::ADMIN_TOOLS, $names);
    }

    public function testAnAdministratorOnThePublicUsageIsOfferedThePublicToolsOnly(): void
    {
        $admin = $this->createFixtureFactory()->admin();

        $names = $this->offered(new AiToolContext(AiActor::admin($admin->getId()), AgentRuntime::SHOPPING_USAGE));

        self::assertSame(self::PUBLIC_TOOLS, $names);
    }

    public function testAVisitorOnThePublicUsageIsOfferedThePublicToolsAndNoAdministratorTool(): void
    {
        $names = $this->offered(new AiToolContext(AiActor::visitor('session-test'), AgentRuntime::SHOPPING_USAGE));

        self::assertSame(self::PUBLIC_TOOLS, $names);
        self::assertSame([], array_intersect($names, self::ADMIN_TOOLS));
    }

    public function testAVisitorOnTheMerchantUsageIsOfferedNothing(): void
    {
        self::assertSame([], $this->offered(new AiToolContext(AiActor::visitor('session-test'), AgentRuntime::MERCHANT_USAGE)));
        self::assertSame([], $this->offered(new AiToolContext(AiActor::customer(1), AgentRuntime::MERCHANT_USAGE)));
    }

    public function testAnAdministratorOnlyGetsTheToolsOfTheRightsOfHisProfile(): void
    {
        $admin = $this->createFixtureFactory()->restrictedAdmin([AdminResources::PRODUCT => [AccessManager::VIEW]]);

        $names = $this->offered(new AiToolContext(AiActor::admin($admin->getId()), AgentRuntime::MERCHANT_USAGE));

        self::assertSame(
            ['commerceagents_get_inventory', 'commerceagents_get_listings', 'commerceagents_get_pricing', 'commerceagents_get_product_reviews'],
            $names,
        );
    }

    public function testARunWithoutAnAdministratorIsOfferedNoToolOfTheRegistry(): void
    {
        self::assertSame([], $this->offered(new AiToolContext(AiActor::system('commerceagents:run'), AgentRuntime::RUN_USAGE)));
    }

    public function testARunForAnAdministratorIsOfferedHisTools(): void
    {
        $admin = $this->createFixtureFactory()->admin();

        $names = $this->offered(new AiToolContext(AiActor::admin($admin->getId()), AgentRuntime::RUN_USAGE));

        self::assertSame(self::ADMIN_TOOLS, $names);
    }

    public function testACallThroughTheRegistryRunsTheToolAndIsJournaled(): void
    {
        $offer = $this->registry()->offer(new AiToolContext(AiActor::visitor('session-test'), AgentRuntime::SHOPPING_USAGE, 'commerceagents.conversation.1', 'en_US'));

        $result = $this->registry()->call(new AiToolCall('toolu_01', 'commerceagents_get_categories', []), $offer->context);

        self::assertSame(AiToolCallStatus::Succeeded, $result->status);
        self::assertArrayHasKey('categories', $result->content);
        $row = AiToolCallLogQuery::create()->findPk($result->logId);
        self::assertNotNull($row);
        self::assertSame('commerceagents_get_categories', $row->getToolName());
        self::assertSame('commerceagents', $row->getModule());
    }

    public function testAnArgumentOutsideTheSchemaIsRefusedBeforeTheToolRuns(): void
    {
        $offer = $this->registry()->offer(new AiToolContext(AiActor::visitor('session-test'), AgentRuntime::SHOPPING_USAGE));

        $result = $this->registry()->call(new AiToolCall('toolu_01', 'commerceagents_get_categories', ['surprise' => 1]), $offer->context);

        self::assertSame(AiToolCallStatus::InvalidArguments, $result->status);
    }

    public function testAnAdministratorToolCalledOnAPublicOfferIsAnUnknownTool(): void
    {
        $offer = $this->registry()->offer(new AiToolContext(AiActor::visitor('session-test'), AgentRuntime::SHOPPING_USAGE));

        $result = $this->registry()->call(new AiToolCall('toolu_02', 'commerceagents_get_customer_profile', ['customer_id' => 1]), $offer->context);

        self::assertSame(AiToolCallStatus::UnknownTool, $result->status);
        self::assertSame(['error' => 'unknown_tool', 'message' => 'Unknown tool: commerceagents_get_customer_profile'], $result->content);
    }

    public function testTheAgentCallsAToolThroughTheRealRegistryAndTheCallIsJournaledUnderItsCorrelation(): void
    {
        $gateway = new FakeAiGateway();
        $gateway
            ->streamed([], FakeAiGateway::response('', toolCalls: [new AiToolCall('toolu_07', 'commerceagents_get_categories', [])]))
            ->streamed(['Voila'], FakeAiGateway::response('Voila'));
        $runtime = new AgentRuntime($gateway, $this->registry(), new ToolRegistry(), new FakeActorResolver(), null);

        $events = iterator_to_array($runtime->runTurn([LlmMessage::user('Que vendez-vous ?')], 'system', new ToolContext(locale: 'en_US'), AgentRuntime::SHOPPING_USAGE, 'commerceagents.conversation.4242'), false);

        self::assertSame('done', end($events)->type);
        $offered = array_map(static fn ($tool): string => $tool->name, $gateway->requests[0]->tools);
        self::assertContains('commerceagents_get_categories', $offered);
        self::assertSame([], array_intersect($offered, self::ADMIN_TOOLS));
        $row = AiToolCallLogQuery::create()->filterByCorrelationId('commerceagents.conversation.4242')->findOne();
        self::assertNotNull($row);
        self::assertSame('commerceagents_get_categories', $row->getToolName());
        self::assertSame('succeeded', $row->getStatus());
    }
}
