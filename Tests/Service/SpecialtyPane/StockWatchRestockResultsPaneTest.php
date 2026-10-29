<?php

declare(strict_types=1);

namespace CommerceAgents\Tests\Service\SpecialtyPane;

use CommerceAgents\Model\AgentDefinition;
use CommerceAgents\Model\AgentRun;
use CommerceAgents\Service\Approval\ToolApprovals;
use CommerceAgents\Service\Run\AgentRunQueue;
use CommerceAgents\Service\SpecialtyPane\StockWatchRestockResultsPane;
use CommerceAgents\Tests\Support\ApprovalRows;
use Thelia\Model\AiToolApproval;
use Thelia\Test\IntegrationTestCase;

/**
 * The real stock-watch-restock Results pane, built
 * from agent_staged_change rows (target_type = pse_stock) -- never the
 * "_specialty_stub.html.twig" placeholder.
 */
final class StockWatchRestockResultsPaneTest extends IntegrationTestCase
{
    private function definition(): AgentDefinition
    {
        $definition = (new AgentDefinition())
            ->setCode('stock-watch-test-'.uniqid('', true))
            ->setTitle('Stock watch test agent');
        $definition->save();

        return $definition;
    }

    /**
     * @param array<string, mixed> $payloadBefore
     * @param array<string, mixed> $payloadAfter
     */
    private function stagedChange(
        ?AgentDefinition $definition,
        string $toolName,
        array $payloadBefore,
        array $payloadAfter,
        string $status = 'pending',
    ): AiToolApproval {
        $correlation = null;
        if (null !== $definition) {
            $run = (new AgentRun())->setAgentDefinitionId($definition->getId())->setStatus(AgentRunQueue::STATUS_DONE);
            $run->save();
            $correlation = ToolApprovals::runCorrelation($run->getId());
        }

        return ApprovalRows::create($toolName, 'product_sale_elements:'.random_int(1, 1_000_000), $payloadBefore, $payloadAfter, $status, $correlation);
    }

    public function testProposalIncludesTheStockChangeAndStatus(): void
    {
        $definition = $this->definition();
        $change = $this->stagedChange(
            $definition,
            'commerceagents_update_stock',
            ['pseRef' => 'SKU-42', 'quantity' => 3],
            ['quantity' => 25],
            'applied',
        );

        $data = (new StockWatchRestockResultsPane())->getViewData($definition);

        $this->assertCount(1, $data['proposals']);
        $proposal = $data['proposals'][0];
        $this->assertSame($change->getId(), $proposal['id']);
        $this->assertSame('SKU-42', $proposal['pseRef']);
        $this->assertSame(3, $proposal['quantityBefore']);
        $this->assertSame(25, $proposal['quantityAfter']);
        $this->assertSame('applied', $proposal['status']);
    }

    public function testEmptyStateWhenTheAgentHasNoProposal(): void
    {
        $definition = $this->definition();

        $data = (new StockWatchRestockResultsPane())->getViewData($definition);

        $this->assertSame([], $data['proposals']);
        $this->assertSame(0, $data['totalCount']);
        $this->assertFalse($data['hasEverRun']);
    }

    /**
     * amendment: an agent
     * that ran and analyzed stock but found nothing actionable must not look
     * identical to one that never ran -- hasEverRun distinguishes the two so
     * the template can point to the run history instead of a plain "nothing
     * yet" message.
     */
    public function testHasEverRunButNoProposalsWhenTheAgentRanWithNothingToPropose(): void
    {
        $definition = $this->definition();
        (new AgentRun())
            ->setAgentDefinitionId($definition->getId())
            ->setStatus(AgentRunQueue::STATUS_DONE)
            ->setStartedAt(new \DateTime())
            ->setFinishedAt(new \DateTime())
            ->save();

        $data = (new StockWatchRestockResultsPane())->getViewData($definition);

        $this->assertSame([], $data['proposals']);
        $this->assertTrue($data['hasEverRun']);
    }

    public function testMissingPayloadKeysFallBackToNullRatherThanCrashing(): void
    {
        $definition = $this->definition();
        $this->stagedChange($definition, 'commerceagents_update_stock', [], []);

        $data = (new StockWatchRestockResultsPane())->getViewData($definition);

        $this->assertCount(1, $data['proposals']);
        $this->assertNull($data['proposals'][0]['pseRef']);
        $this->assertNull($data['proposals'][0]['quantityBefore']);
        $this->assertNull($data['proposals'][0]['quantityAfter']);
    }

    public function testIgnoresChangesFromAnotherAgent(): void
    {
        $definition = $this->definition();
        $otherDefinition = $this->definition();
        $this->stagedChange($otherDefinition, 'commerceagents_update_stock', ['pseRef' => 'SKU-1', 'quantity' => 0], ['quantity' => 10]);

        $data = (new StockWatchRestockResultsPane())->getViewData($definition);

        $this->assertSame([], $data['proposals']);
    }

    public function testIgnoresChangesOfAnotherTool(): void
    {
        $definition = $this->definition();
        $this->stagedChange($definition, 'commerceagents_update_price', ['price' => 10], ['price' => 12]);

        $data = (new StockWatchRestockResultsPane())->getViewData($definition);

        $this->assertSame([], $data['proposals']);
    }

    public function testCapsAtTwentyMostRecentProposalsAndReportsTheTotal(): void
    {
        $definition = $this->definition();
        for ($i = 0; $i < 21; ++$i) {
            $this->stagedChange($definition, 'commerceagents_update_stock', ['pseRef' => 'SKU-'.$i, 'quantity' => $i], ['quantity' => $i + 1]);
        }

        $data = (new StockWatchRestockResultsPane())->getViewData($definition);

        $this->assertCount(20, $data['proposals']);
        $this->assertSame(21, $data['totalCount']);
        $this->assertSame(20, $data['maxProposals']);
    }
}
