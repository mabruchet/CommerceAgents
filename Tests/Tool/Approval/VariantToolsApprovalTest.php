<?php

declare(strict_types=1);

namespace CommerceAgents\Tests\Tool\Approval;

use Thelia\Domain\Ai\Tool\AiToolCallStatus;
use Thelia\Model\Admin;
use Thelia\Model\CurrencyQuery;
use Thelia\Model\Map\ProductPriceTableMap;
use Thelia\Model\Map\ProductSaleElementsTableMap;
use Thelia\Model\ProductPriceQuery;
use Thelia\Model\ProductSaleElements;
use Thelia\Model\ProductSaleElementsQuery;
use Thelia\Test\FixtureFactory;

/**
 * Price, stock and restock proposals: the variant is untouched until an administrator approves, a variant that
 * changed in between makes the approval fail instead of overwriting, and a decision is taken once.
 */
final class VariantToolsApprovalTest extends ApprovedToolTestCase
{
    private FixtureFactory $factory;

    private Admin $admin;

    private ProductSaleElements $pse;

    protected function setUp(): void
    {
        parent::setUp();

        $this->factory = $this->createFixtureFactory();
        $this->admin = $this->factory->admin();
        $currency = CurrencyQuery::create()->filterByByDefault(true)->findOne();
        self::assertNotNull($currency);
        $product = $this->factory->product($this->factory->category(), $this->factory->taxRule(), $currency, ['basePrice' => 20.0]);
        $pse = ProductSaleElementsQuery::create()->filterByProductId($product->getId())->filterByIsDefault(true)->findOne();
        self::assertNotNull($pse);
        $this->pse = $pse;
    }

    private function priceNow(): string
    {
        ProductPriceTableMap::clearInstancePool();

        return (string) ProductPriceQuery::create()->filterByProductSaleElementsId($this->pse->getId())->findOne()?->getPrice();
    }

    private function stockNow(): float
    {
        ProductSaleElementsTableMap::clearInstancePool();

        return (float) ProductSaleElementsQuery::create()->findPk($this->pse->getId())?->getQuantity();
    }

    public function testAPriceProposalIsStoredAndNothingIsWrittenBeforeTheApproval(): void
    {
        $before = $this->priceNow();

        $id = $this->propose($this->admin, 'commerceagents_update_price', ['pse_id' => $this->pse->getId(), 'new_price' => '14.90']);

        self::assertSame('pending', $this->statusOf($id));
        self::assertSame($before, $this->priceNow());
    }

    public function testApprovingAPriceProposalWritesThePriceOnceAndNeverTwice(): void
    {
        $id = $this->propose($this->admin, 'commerceagents_update_price', ['pse_id' => $this->pse->getId(), 'new_price' => '14.90']);

        $this->assertApplied($this->approve($this->admin, $id));

        self::assertSame('14.900000', $this->priceNow());
        $this->assertASecondDecisionIsRefused($this->admin, $id);
        self::assertSame('14.900000', $this->priceNow());
    }

    public function testAPriceThatChangedSinceTheProposalMakesTheApprovalFailAndKeepsTheOtherChange(): void
    {
        $id = $this->propose($this->admin, 'commerceagents_update_price', ['pse_id' => $this->pse->getId(), 'new_price' => '14.90']);
        // Another channel (the product form, an import) reprices the variant after the proposal.
        $row = ProductPriceQuery::create()->filterByProductSaleElementsId($this->pse->getId())->findOne();
        $row?->setPrice('18.00')->save();

        $view = $this->approve($this->admin, $id);

        $this->assertFailedWith($view, 'The price changed since the proposal.');
        self::assertSame('18.000000', $this->priceNow());
    }

    public function testAZeroOrUnchangedPriceIsRefusedAtTheProposal(): void
    {
        $zero = $this->ask($this->admin, 'commerceagents_update_price', ['pse_id' => $this->pse->getId(), 'new_price' => '0']);
        $same = $this->ask($this->admin, 'commerceagents_update_price', ['pse_id' => $this->pse->getId(), 'new_price' => $this->priceNow()]);

        self::assertSame(AiToolCallStatus::Failed, $zero->status);
        self::assertSame('new_price must be greater than zero.', $zero->content['message']);
        self::assertSame(AiToolCallStatus::Failed, $same->status);
    }

    public function testAPriceGivenAsAFloatIsRefusedBySchema(): void
    {
        $result = $this->ask($this->admin, 'commerceagents_update_price', ['pse_id' => $this->pse->getId(), 'new_price' => 14.9]);

        self::assertSame(AiToolCallStatus::InvalidArguments, $result->status);
    }

    public function testAStockProposalWritesNothingThenTheApprovalWritesIt(): void
    {
        $id = $this->propose($this->admin, 'commerceagents_update_stock', ['pse_id' => $this->pse->getId(), 'new_quantity' => 42]);
        $unchanged = $this->stockNow();

        self::assertNotSame(42.0, $unchanged);

        $this->assertApplied($this->approve($this->admin, $id));

        self::assertSame(42.0, $this->stockNow());
        $this->assertASecondDecisionIsRefused($this->admin, $id);
    }

    public function testAStockThatChangedSinceTheProposalMakesTheApprovalFail(): void
    {
        $id = $this->propose($this->admin, 'commerceagents_update_stock', ['pse_id' => $this->pse->getId(), 'new_quantity' => 42]);
        $this->pse->setQuantity(7)->save();

        $view = $this->approve($this->admin, $id);

        $this->assertFailedWith($view, 'The stock changed since the proposal.');
        self::assertSame(7.0, $this->stockNow());
    }

    public function testANegativeStockIsRefusedBySchema(): void
    {
        $result = $this->ask($this->admin, 'commerceagents_update_stock', ['pse_id' => $this->pse->getId(), 'new_quantity' => -1]);

        self::assertSame(AiToolCallStatus::InvalidArguments, $result->status);
    }

    public function testAnAdministratorWithoutTheRightToUpdateProductsIsNeverOfferedTheWriteTools(): void
    {
        $viewer = $this->factory->restrictedAdmin(['admin.product' => ['VIEW']]);

        $result = $this->ask($viewer, 'commerceagents_update_price', ['pse_id' => $this->pse->getId(), 'new_price' => '14.90']);

        self::assertSame(AiToolCallStatus::UnknownTool, $result->status);
    }

    public function testAnApproverWithoutTheRightCannotApprove(): void
    {
        $id = $this->propose($this->admin, 'commerceagents_update_price', ['pse_id' => $this->pse->getId(), 'new_price' => '14.90']);
        $viewer = $this->factory->restrictedAdmin(['admin.product' => ['VIEW']]);

        $this->logInAsAdmin($viewer);
        try {
            $this->approvals()->approve($id);
            self::fail('The approval of a change the approver has no right on was accepted.');
        } catch (\Thelia\Domain\Ai\Tool\Exception\AiToolApprovalException $exception) {
            // The core answers as if the change did not exist, so that a forged id reveals nothing.
            self::assertSame(\Thelia\Domain\Ai\Tool\Exception\AiToolApprovalFailure::NotFound, $exception->reason);
        }
        self::assertSame('pending', $this->statusOf($id));
    }
}
