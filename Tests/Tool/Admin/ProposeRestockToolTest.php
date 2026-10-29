<?php

declare(strict_types=1);

namespace CommerceAgents\Tests\Tool\Admin;

use CommerceAgents\Service\Merchant\PseUpdateEventBuilder;
use CommerceAgents\Service\Merchant\VariantChanges;
use CommerceAgents\Tests\Support\FakeCampaignGateway;
use CommerceAgents\Tests\Support\FakeSalesVelocityGateway;
use CommerceAgents\Tests\Support\ToolTestContext;
use CommerceAgents\Tool\Admin\ProposeRestockTool;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Thelia\Domain\Ai\AiActorType;
use Thelia\Domain\Ai\Tool\AiApprovedChange;
use Thelia\Domain\Ai\Tool\Exception\AiStaleChangeException;
use Thelia\Domain\Ai\Tool\Exception\AiToolFailedException;
use Thelia\Model\CurrencyQuery;
use Thelia\Model\Map\ProductSaleElementsTableMap;
use Thelia\Model\ProductSaleElementsQuery;
use Thelia\Test\IntegrationTestCase;

/**
 * The restock tool proposes the new stock level with the figures behind it; the approval writes it through the
 * same path as the stock tool, and refuses when the stock moved since.
 */
final class ProposeRestockToolTest extends IntegrationTestCase
{
    private int $pseId;

    protected function setUp(): void
    {
        parent::setUp();

        $factory = $this->createFixtureFactory();
        $currency = CurrencyQuery::create()->filterByByDefault(true)->findOne();
        self::assertNotNull($currency);
        $product = $factory->product($factory->category(), $factory->taxRule(), $currency, ['basePrice' => 20.0]);
        $pse = ProductSaleElementsQuery::create()->filterByProductId($product->getId())->filterByIsDefault(true)->findOne();
        self::assertNotNull($pse);
        $pse->setQuantity(4)->save();
        $this->pseId = $pse->getId();
    }

    /**
     * @param array{quantity?: float, velocityPerWeek?: float, error?: string} $velocity
     */
    private function tool(array $velocity = [], bool $campaign = false): ProposeRestockTool
    {
        return new ProposeRestockTool(
            new FakeSalesVelocityGateway(array_merge([
                'pseId' => $this->pseId,
                'pseRef' => 'BUR-OSLO-01',
                'productId' => 6,
                'productRef' => 'PROD006',
                'quantity' => 4.0,
                'weeks' => 4,
                'unitsSold' => 24.0,
                'velocityPerWeek' => 6.0,
                'windowStart' => '2026-08-24',
                'windowEnd' => '2026-09-21',
            ], $velocity)),
            new FakeCampaignGateway(activeSaleProductIds: $campaign ? [6] : []),
            new VariantChanges(new PseUpdateEventBuilder(), $this->getService(EventDispatcherInterface::class)),
        );
    }

    /**
     * @param array{target: string, before: array<string, mixed>, after: array<string, mixed>} $proposal
     * @param array<string, mixed>|null                                                        $before
     */
    private function approved(array $proposal, ?array $before = null): AiApprovedChange
    {
        return new AiApprovedChange(1, 'commerceagents_propose_restock', $proposal['target'], [], $before ?? $proposal['before'], $proposal['after'], 1, AiActorType::Admin);
    }

    /**
     * @return array{target: string, before: array<string, mixed>, after: array<string, mixed>}
     */
    private function proposal(ProposeRestockTool $tool): array
    {
        $proposal = $tool->propose(['pse_id' => $this->pseId], ToolTestContext::admin());

        return ['target' => $proposal->target, 'before' => $proposal->before, 'after' => $proposal->after];
    }

    private function stock(): float
    {
        ProductSaleElementsTableMap::clearInstancePool();

        return (float) ProductSaleElementsQuery::create()->findPk($this->pseId)?->getQuantity();
    }

    public function testProposesTheNewStockWithTheFourExpectedFigures(): void
    {
        $proposal = $this->proposal($this->tool(campaign: true));

        self::assertSame('product_sale_elements:'.$this->pseId, $proposal['target']);
        self::assertSame(4.0, $proposal['before']['quantity']);
        self::assertSame(36.0, $proposal['after']['quantity']);
        self::assertSame(6.0, $proposal['after']['velocityPerWeek']);
        self::assertNotNull($proposal['after']['estimatedStockoutDate']);
        self::assertSame(32, $proposal['after']['proposedQuantity']);
        self::assertTrue($proposal['after']['onActiveCampaign']);
        self::assertSame(4.0, $this->stock(), 'a proposal writes nothing');
    }

    public function testNotOnActiveCampaignIsReported(): void
    {
        self::assertFalse($this->proposal($this->tool())['after']['onActiveCampaign']);
    }

    public function testNoRestockIsProposedWhenStockAlreadyCoversTheWindow(): void
    {
        $this->expectException(AiToolFailedException::class);
        $this->expectExceptionMessage('already covers 6 week(s)');

        $this->tool(['quantity' => 100.0])->propose(['pse_id' => $this->pseId], ToolTestContext::admin());
    }

    public function testNoStockoutDateWhenVelocityIsZeroAndNothingToReorder(): void
    {
        $this->expectException(AiToolFailedException::class);

        $this->tool(['velocityPerWeek' => 0.0])->propose(['pse_id' => $this->pseId], ToolTestContext::admin());
    }

    public function testAVelocityGatewayErrorGoesBackToTheModel(): void
    {
        $this->expectException(AiToolFailedException::class);
        $this->expectExceptionMessage('Variant not found');

        $this->tool(['error' => 'Variant not found'])->propose(['pse_id' => 999], ToolTestContext::admin());
    }

    public function testTheApprovalWritesTheStockWhenItIsStillWhatTheProposalSaw(): void
    {
        $tool = $this->tool();

        $tool->apply($this->approved($this->proposal($tool)));

        self::assertSame(36.0, $this->stock());
    }

    public function testTheApprovalRefusesWhenTheStockMovedSinceAndWritesNothing(): void
    {
        $tool = $this->tool();
        $proposal = $this->proposal($tool);
        ProductSaleElementsQuery::create()->findPk($this->pseId)?->setQuantity(9)->save();

        try {
            $tool->apply($this->approved($proposal));
            self::fail('A stale restock was applied.');
        } catch (AiStaleChangeException) {
            self::assertSame(9.0, $this->stock());
        }
    }

    public function testSchema(): void
    {
        $schema = $this->tool()->inputSchema();

        self::assertSame(['pse_id'], $schema['required']);
        self::assertFalse($schema['additionalProperties']);
    }
}
