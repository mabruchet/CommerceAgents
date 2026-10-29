<?php

declare(strict_types=1);

namespace CommerceAgents\Tests\Controller\Admin;

use CommerceAgents\Controller\Admin\BriefController;
use CommerceAgents\Model\AgentDefinition;
use CommerceAgents\Model\AgentRun;
use CommerceAgents\Service\Approval\ToolApprovals;
use CommerceAgents\Service\Run\AgentRunQueue;
use CommerceAgents\Tests\Support\ApprovalRows;
use CommerceAgents\Tests\Support\ModuleViewer;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Routing\RouterInterface;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Test\FixtureFactory;
use Thelia\Test\WebIntegrationTestCase;
use Thelia\Tests\Support\BackOffice\AdminSessionInjector;

/**
 * "Le Brief" only reads: it lists the proposals waiting in the approval table of the core, grouped by urgency, and
 * offers no way to decide them. The decision belongs to the approval console of the core.
 */
final class BriefControllerTest extends WebIntegrationTestCase
{
    private AdminSessionInjector $injector;

    protected function setUp(): void
    {
        parent::setUp();

        $this->injector = new AdminSessionInjector();
        $this->getService(EventDispatcherInterface::class)->addSubscriber($this->injector);

        $admin = (new FixtureFactory($this->getPropelConnection()))->admin();
        $admin->eraseCredentials();
        $this->injector->setAdmin($admin);
    }

    protected function tearDown(): void
    {
        $this->injector->clear();
        parent::tearDown();
    }

    public function testTheBriefListsTheProposalsOfTheAgentsAndOffersNoDecision(): void
    {
        $definition = (new AgentDefinition())->setCode('brief-test-'.uniqid())->setTitle('Brief test agent')->setEnabled(1);
        $definition->save($this->getPropelConnection());
        $run = (new AgentRun())->setAgentDefinitionId($definition->getId())->setStatus(AgentRunQueue::STATUS_DONE);
        $run->save($this->getPropelConnection());
        $stock = ApprovalRows::create('commerceagents_update_stock', 'product_sale_elements:5', ['quantity' => 1], ['quantity' => 9], correlationId: ToolApprovals::runCorrelation($run->getId()));
        $price = ApprovalRows::create('commerceagents_update_price', 'product_sale_elements:6', correlationId: ToolApprovals::runCorrelation($run->getId()));

        $this->assertPageRenders('/admin/merchant-agent/changes');

        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString(\sprintf('data-change-id="%d"', $stock->getId()), $html);
        self::assertStringContainsString(\sprintf('data-change-id="%d"', $price->getId()), $html);
        self::assertStringContainsString('Brief test agent', $html);
        self::assertStringContainsString('data-testid="brief-approvals-hint"', $html);
        self::assertStringNotContainsString('/approve', $html);
        self::assertStringNotContainsString('/reject', $html);
        self::assertStringNotContainsString('type="submit" class="btn btn-sm btn-primary"', $html);
    }

    public function testAProposalIsShownOnlyToAnAdministratorWhoHoldsTheRightOfItsTool(): void
    {
        $price = ApprovalRows::create('commerceagents_update_price', 'product_sale_elements:16');
        $price->setAclAccess(AccessManager::UPDATE)->save();

        $this->injector->setAdmin(ModuleViewer::create($this->getPropelConnection()));
        $this->assertPageRenders('/admin/merchant-agent/changes');
        self::assertStringNotContainsString(\sprintf('data-change-id="%d"', $price->getId()), (string) $this->client->getResponse()->getContent(), 'viewing the module is not the right of the tool');

        $this->injector->setAdmin(ModuleViewer::create($this->getPropelConnection(), [AdminResources::PRODUCT => [AccessManager::UPDATE]]));
        $this->assertPageRenders('/admin/merchant-agent/changes');
        self::assertStringContainsString(\sprintf('data-change-id="%d"', $price->getId()), (string) $this->client->getResponse()->getContent());
    }

    public function testTheBriefFiltersOnOneAgent(): void
    {
        $definition = (new AgentDefinition())->setCode('brief-filter-'.uniqid())->setTitle('Filter agent')->setEnabled(1);
        $definition->save($this->getPropelConnection());
        $run = (new AgentRun())->setAgentDefinitionId($definition->getId())->setStatus(AgentRunQueue::STATUS_DONE);
        $run->save($this->getPropelConnection());
        $mine = ApprovalRows::create('commerceagents_update_stock', 'product_sale_elements:7', correlationId: ToolApprovals::runCorrelation($run->getId()));
        $other = ApprovalRows::create('commerceagents_update_stock', 'product_sale_elements:8', correlationId: ToolApprovals::runCorrelation(987654321));

        $this->assertPageRenders('/admin/merchant-agent/changes?agentId='.$definition->getId());

        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString(\sprintf('data-change-id="%d"', $mine->getId()), $html);
        self::assertStringNotContainsString(\sprintf('data-change-id="%d"', $other->getId()), $html);
        self::assertStringContainsString('data-testid="changes-agent-filter"', $html);
    }

    public function testTheOldDecisionRoutesAreGone(): void
    {
        $router = $this->getService(RouterInterface::class);

        foreach (['commerceagents_change_approve', 'commerceagents_change_reject', 'commerceagents_change_suggestions'] as $name) {
            self::assertNull($router->getRouteCollection()->get($name), $name);
        }
        self::assertNotNull($router->getRouteCollection()->get('commerceagents_changes'));
        self::assertSame('commerceagents_changes', BriefController::CSRF_TOKEN_ID);
    }
}
