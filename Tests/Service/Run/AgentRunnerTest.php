<?php

declare(strict_types=1);

namespace CommerceAgents\Tests\Service\Run;

use CommerceAgents\Agent\AgentRuntime;
use CommerceAgents\Agent\Tool\ToolRegistry;
use CommerceAgents\Model\AgentConversationQuery;
use CommerceAgents\Model\AgentDefinition;
use CommerceAgents\Model\AgentDefinitionQuery;
use CommerceAgents\Model\AgentRun;
use CommerceAgents\Service\AgentMemoryManager;
use CommerceAgents\Service\ConversationService;
use CommerceAgents\Service\Locale\AssistantLocaleResolver;
use CommerceAgents\Service\Run\AgentRunner;
use CommerceAgents\Service\Run\AgentRunQueue;
use CommerceAgents\Service\SystemPromptFactory;
use CommerceAgents\Tests\Support\FakeAiGateway;
use Psr\Log\NullLogger;
use Thelia\Domain\Ai\Exception\AiBudgetExceededException;
use Thelia\Domain\Ai\Exception\AiProviderUnavailableException;
use Thelia\Test\IntegrationTestCase;

/**
 * A scheduled run goes through the AI gateway under `commerceagents.agent_run`
 * with the system actor: nobody is in front of the screen, so the outcome is
 * all the merchant sees on the run.
 */
final class AgentRunnerTest extends IntegrationTestCase
{
    private FakeAiGateway $gateway;

    protected function setUp(): void
    {
        parent::setUp();

        $this->gateway = new FakeAiGateway();
    }

    protected function tearDown(): void
    {
        AgentDefinitionQuery::create()->filterByCode('runner-test-%', \Propel\Runtime\ActiveQuery\Criteria::LIKE)->delete();
        AgentConversationQuery::create()->filterBySessionRef('agent_run:%')->delete();

        parent::tearDown();
    }

    private function runner(?\CommerceAgents\Tests\Support\FakeAiToolRegistry $tools = null): AgentRunner
    {
        return new AgentRunner(
            new AgentRuntime($this->gateway, $tools ?? new \CommerceAgents\Tests\Support\FakeAiToolRegistry(), new ToolRegistry(), new \CommerceAgents\Tests\Support\FakeActorResolver()),
            $this->getService(ConversationService::class),
            $this->getService(SystemPromptFactory::class),
            $this->getService(AgentMemoryManager::class),
            new NullLogger(),
            $this->getService(AssistantLocaleResolver::class),
        );
    }

    private function queuedRun(string $context = '{}'): AgentRun
    {
        $definition = (new AgentDefinition())
            ->setCode('runner-test-'.uniqid())
            ->setTitle('Runner test')
            ->setEnabled(1);
        $definition->save($this->getPropelConnection());

        $run = (new AgentRun())
            ->setAgentDefinitionId($definition->getId())
            ->setStatus(AgentRunQueue::STATUS_QUEUED)
            ->setContext($context);
        $run->save($this->getPropelConnection());

        return $run;
    }

    public function testARunAsksTheGatewayUnderItsUsageAsTheSystemActor(): void
    {
        $this->gateway->streamed(['All quiet.'], FakeAiGateway::response('All quiet.'));
        $run = $this->queuedRun();

        $finished = $this->runner()->executeRun($run);

        $this->assertSame(AgentRunQueue::STATUS_DONE, $finished->getStatus());
        $this->assertSame('All quiet.', $finished->getSummary());
        $request = $this->gateway->requests[0];
        $this->assertSame('commerceagents.agent_run', $request->usageId);
        $this->assertSame('system', $request->actor?->type->value);
        $this->assertSame('commerceagents.run.'.$run->getId(), $request->correlationId);
    }

    public function testARunStartedByAnAdministratorActsForHimAndTheRegistryOffersHisTools(): void
    {
        $this->gateway->streamed(['Done.'], FakeAiGateway::response('Done.'));
        $tools = new \CommerceAgents\Tests\Support\FakeAiToolRegistry();

        $this->runner($tools)->executeRun($this->queuedRun('{"admin_id": 5}'));

        $this->assertSame('admin', $this->gateway->requests[0]->actor->type->value);
        $this->assertSame('5', $this->gateway->requests[0]->actor->identifier);
        $this->assertSame('admin', $tools->offeredFor[0]->actor->type->value);
        $this->assertSame('5', $tools->offeredFor[0]->actor->identifier);
        $this->assertSame('commerceagents.agent_run', $tools->offeredFor[0]->usageId);
    }

    public function testARunWithoutAnAdministratorActsAsTheSystemAndTheRegistryKnowsIt(): void
    {
        $this->gateway->streamed(['Done.'], FakeAiGateway::response('Done.'));
        $tools = new \CommerceAgents\Tests\Support\FakeAiToolRegistry();

        $this->runner($tools)->executeRun($this->queuedRun());

        $this->assertSame('system', $tools->offeredFor[0]->actor->type->value);
    }

    public function testASpentBudgetSkipsTheRunWithoutCountingAFailureOfTheAgent(): void
    {
        $this->gateway->answer(new AiBudgetExceededException('commerceagents.agent_run'));
        $run = $this->queuedRun();

        $finished = $this->runner()->executeRun($run);

        $this->assertSame(AgentRunQueue::STATUS_SKIPPED_BUDGET, $finished->getStatus());
        $this->assertSame(0, $finished->getAgentDefinition()->getConsecutiveFailures(), 'a decision of the shop does not trip the circuit breaker');
    }

    public function testAProviderOutageFailsTheRunWithAGenericMessage(): void
    {
        $this->gateway->answer(new AiProviderUnavailableException('mistral-main', true, 'HTTP 503 from https://internal.example/v1'));
        $run = $this->queuedRun();

        $finished = $this->runner()->executeRun($run);

        $this->assertSame(AgentRunQueue::STATUS_FAILED, $finished->getStatus());
        $this->assertStringNotContainsString('internal.example', (string) $finished->getError());
        $this->assertSame(1, $finished->getAgentDefinition()->getConsecutiveFailures());
    }

    public function testACrashLeavesOnlyAGenericMessageOnTheRun(): void
    {
        $this->gateway->answer(new \RuntimeException('SQLSTATE[HY000] db.internal'));
        $run = $this->queuedRun();

        $finished = $this->runner()->executeRun($run);

        $this->assertSame(AgentRunQueue::STATUS_FAILED, $finished->getStatus());
        $this->assertStringNotContainsString('db.internal', (string) $finished->getError());
    }

    public function testARecoveredToolFailureNamesTheToolOnTheRunWithoutTheTextOfItsError(): void
    {
        $definition = new \Thelia\Domain\Ai\AiToolDefinition('commerceagents_send_email_to_customer', 'A tool', ['type' => 'object', 'additionalProperties' => false, 'properties' => new \stdClass()]);
        $tools = new \CommerceAgents\Tests\Support\FakeAiToolRegistry([$definition], ['commerceagents_send_email_to_customer' => ['error' => 'Customer jean@example.com has no e-mail address on file.']]);
        $this->gateway
            ->streamed([], FakeAiGateway::response('', toolCalls: [new \Thelia\Domain\Ai\AiToolCall('tc_1', 'commerceagents_send_email_to_customer', [])]))
            ->streamed(['done'], FakeAiGateway::response('done'));
        $run = $this->queuedRun();

        $finished = $this->runner($tools)->executeRun($run);

        $this->assertSame(AgentRunQueue::STATUS_DONE, $finished->getStatus());
        $this->assertStringContainsString('commerceagents_send_email_to_customer', (string) $finished->getError());
        $this->assertStringNotContainsString('jean@example.com', (string) $finished->getError());
    }
}
