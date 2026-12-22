<?php

declare(strict_types=1);

namespace CommerceAgents\Tests\Service\Run;

use CommerceAgents\Model\AgentDefinition;
use CommerceAgents\Model\AgentRun;
use CommerceAgents\Model\AgentRunQuery;
use CommerceAgents\Model\AgentTrigger;
use CommerceAgents\Service\Approval\ToolApprovals;
use CommerceAgents\Service\Locale\AssistantLocaleResolver;
use CommerceAgents\Service\Run\AbandonedCartFinder;
use CommerceAgents\Service\Run\AgentRunQueue;
use CommerceAgents\Service\Run\AgentTriggerType;
use CommerceAgents\Service\Run\LowStockFinder;
use CommerceAgents\Tests\Support\ApprovalRows;
use CommerceAgents\Tests\Support\FakeSiteDefaultLocaleProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Thelia\Model\CartItemQuery;
use Thelia\Test\FixtureFactory;
use Thelia\Test\IntegrationTestCase;

/**
 * The two business-cron triggers and the event
 * dedup they share with the event trigger. Real fixtures, real Propel
 * queries — this is exactly the that cron queries detect it (tests with
 * fixtures) acceptance criterion.
 */
class AgentRunQueueTest extends IntegrationTestCase
{
    private AgentRunQueue $queue;

    private FixtureFactory $factory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->queue = new AgentRunQueue(
            new NullLogger(),
            new AbandonedCartFinder(),
            new LowStockFinder(),
            new AssistantLocaleResolver(new FakeSiteDefaultLocaleProvider('en_US')),
            new ToolApprovals(),
        );
        $this->factory = $this->createFixtureFactory();
    }

    public function testEnqueueForEventDeduplicatesByDedupKey(): void
    {
        $agent = $this->createAgentDefinition();
        $this->createTrigger($agent, AgentTriggerType::EVENT, eventName: 'action.order.pay');

        $first = $this->queue->enqueueForEvent('action.order.pay', 'order:1234:paid');
        $second = $this->queue->enqueueForEvent('action.order.pay', 'order:1234:paid');

        self::assertCount(1, $first);
        self::assertSame([], $second, 'a second dispatch of the same dedup_key must not queue a duplicate run');
        self::assertSame(
            1,
            AgentRunQuery::create()->filterByDedupKey('order:1234:paid')->count(),
            'exactly one agent_run row for the dedup key',
        );
        self::assertSame(AgentRunQueue::STATUS_QUEUED, $first[0]->getStatus());
    }

    public function testEnqueueForEventSkipsWhenConditionsDoNotMatch(): void
    {
        $agent = $this->createAgentDefinition();
        $this->createTrigger($agent, AgentTriggerType::EVENT, eventName: 'action.order.updateStatus', conditions: '{"target_statuses": [99]}');

        $runs = $this->queue->enqueueForEvent('action.order.updateStatus', 'order:1:status:5', ['status_id' => 5]);

        self::assertSame([], $runs);
    }

    /**
     * "plafond quotidien de propositions": once a trigger has
     * queued `max_per_day` runs today, a further match is skipped rather than
     * queued, even though it is a distinct (non-duplicate) dedup_key.
     */
    public function testEnqueueForEventSkipsWhenDailyCapAlreadyReached(): void
    {
        $agent = $this->createAgentDefinition();
        $this->createTrigger($agent, AgentTriggerType::EVENT, eventName: 'action.order.pay', conditions: '{"max_per_day": 1}');

        $first = $this->queue->enqueueForEvent('action.order.pay', 'order:1:paid');
        $second = $this->queue->enqueueForEvent('action.order.pay', 'order:2:paid');

        self::assertCount(1, $first, 'the first run of the day is queued normally');
        self::assertSame([], $second, 'a second, distinct run the same day is blocked by the daily cap, not by dedup');
    }

    public function testEnqueueForEventSkipsDisabledAgent(): void
    {
        $agent = $this->createAgentDefinition(enabled: false);
        $this->createTrigger($agent, AgentTriggerType::EVENT, eventName: 'action.createCustomer');

        $runs = $this->queue->enqueueForEvent('action.createCustomer', 'customer:1:created');

        self::assertSame([], $runs);
    }

    public function testEnqueueDueAbandonedCartRunsDetectsOldCartWithoutOrder(): void
    {
        $now = new \DateTimeImmutable('2026-09-15 10:00:00');
        $agent = $this->createAgentDefinition();
        $this->createTrigger($agent, AgentTriggerType::ABANDONED_CART, conditions: '{"delay_hours": 2}', nextRunAt: $now);

        $customer = $this->factory->customer($this->factory->customerTitle());
        $cart = $this->factory->cart($customer);
        $product = $this->factory->product($this->factory->category(), $this->factory->taxRule(), $this->factory->currency());
        $this->factory->cartItem($cart, $product);
        $cart->setUpdatedAt(\DateTime::createFromImmutable($now->modify('-3 hours')))->save($this->getPropelConnection());

        $runs = $this->queue->enqueueDueAbandonedCartRuns($now);

        self::assertContains($cart->getId(), $this->cartIdsFrom($runs));
    }

    public function testACartIsChasedOnceAndNotAgainOnTheFollowingDays(): void
    {
        $now = new \DateTimeImmutable('2026-09-15 10:00:00');
        $trigger = $this->abandonedCartTrigger($now);
        $cart = $this->abandonedCart($now->modify('-3 hours'));

        self::assertContains($cart->getId(), $this->cartIdsFrom($this->queue->enqueueDueAbandonedCartRuns($now)));

        foreach (['+1 day', '+2 days', '+30 days'] as $later) {
            self::assertNotContains($cart->getId(), $this->cartIdsFrom($this->chaseAgain($trigger, $now->modify($later))), $later);
        }
    }

    public function testSavingTheTriggersOfTheAgentAgainDoesNotChaseTheSameCartTwice(): void
    {
        $now = new \DateTimeImmutable('2026-09-15 10:00:00');
        $trigger = $this->abandonedCartTrigger($now);
        $cart = $this->abandonedCart($now->modify('-3 hours'));
        $this->queue->enqueueDueAbandonedCartRuns($now);

        $agent = $trigger->getAgentDefinition();
        $trigger->delete($this->getPropelConnection());
        $tomorrow = $now->modify('+1 day');
        $this->createTrigger($agent, AgentTriggerType::ABANDONED_CART, conditions: '{"delay_hours": 2}', nextRunAt: $tomorrow);

        self::assertNotContains($cart->getId(), $this->cartIdsFrom($this->queue->enqueueDueAbandonedCartRuns($tomorrow)));
    }

    public function testACartTheCustomerChangedIsChasedAgain(): void
    {
        $now = new \DateTimeImmutable('2026-09-15 10:00:00');
        $trigger = $this->abandonedCartTrigger($now);
        $cart = $this->abandonedCart($now->modify('-3 hours'));
        $this->queue->enqueueDueAbandonedCartRuns($now);

        CartItemQuery::create()->filterByCartId($cart->getId())->findOne()->setQuantity(2)->save($this->getPropelConnection());
        $this->leaveAt($cart, $now->modify('+1 day'));

        self::assertContains($cart->getId(), $this->cartIdsFrom($this->chaseAgain($trigger, $now->modify('+2 days'))));
    }

    /** Its mission names a delay: without the age of the cart, the agent cannot tell it has passed and writes nothing. */
    public function testTheAgentIsToldHowLongTheCartHasBeenLeft(): void
    {
        $now = new \DateTimeImmutable('2026-09-15 10:00:00');
        $this->abandonedCartTrigger($now);
        $cart = $this->abandonedCart($now->modify('-50 hours'));

        $contexts = array_map(static fn (AgentRun $run): array => json_decode((string) $run->getContext(), true), $this->queue->enqueueDueAbandonedCartRuns($now));
        $context = array_column($contexts, null, 'cart_id')[$cart->getId()];

        self::assertSame($now->modify('-50 hours')->format(\DATE_ATOM), $context['cart_last_changed_at']);
        self::assertSame(50, $context['hours_since_last_change']);
        self::assertSame(2, $context['delay_hours_set_by_merchant']);
        self::assertTrue($context['abandonment_delay_reached']);
    }

    public function testACartSavedAgainWithTheSameContentIsNotChasedAgain(): void
    {
        $now = new \DateTimeImmutable('2026-09-15 10:00:00');
        $trigger = $this->abandonedCartTrigger($now);
        $cart = $this->abandonedCart($now->modify('-3 hours'));
        $this->queue->enqueueDueAbandonedCartRuns($now);

        $this->leaveAt($cart, $now->modify('+1 day'));

        self::assertNotContains($cart->getId(), $this->cartIdsFrom($this->chaseAgain($trigger, $now->modify('+2 days'))));
    }

    public function testTheCopyOfTheCartMadeWhenTheCustomerSignsInIsNotChasedAgain(): void
    {
        $now = new \DateTimeImmutable('2026-09-15 10:00:00');
        $trigger = $this->abandonedCartTrigger($now);
        $cart = $this->abandonedCart($now->modify('-3 hours'));
        $this->queue->enqueueDueAbandonedCartRuns($now);

        $line = CartItemQuery::create()->filterByCartId($cart->getId())->findOne();
        $copy = $this->factory->cart($cart->getCustomer());
        $this->factory->cartItem($copy, $line->getProduct(), $line->getProductSaleElements());
        $cart->delete($this->getPropelConnection());
        $this->leaveAt($copy, $now->modify('+1 day'));

        self::assertNotContains($copy->getId(), $this->cartIdsFrom($this->chaseAgain($trigger, $now->modify('+2 days'))));
    }

    #[DataProvider('runsThatWroteToNobody')]
    public function testARunThatStoppedAfterProposingItsEmailIsNotTriedAgain(string $status): void
    {
        $now = new \DateTimeImmutable('2026-09-15 10:00:00');
        $trigger = $this->abandonedCartTrigger($now);
        $cart = $this->abandonedCart($now->modify('-3 hours'));
        foreach ($this->queue->enqueueDueAbandonedCartRuns($now) as $run) {
            $run->setStatus($status)->save($this->getPropelConnection());
            ApprovalRows::create('commerceagents_send_email_to_customer', 'customer:'.$cart->getCustomerId(), correlationId: ToolApprovals::runCorrelation($run->getId()));
        }

        self::assertNotContains($cart->getId(), $this->cartIdsFrom($this->chaseAgain($trigger, $now->modify('+1 day'))));
    }

    #[DataProvider('runsThatWroteToNobody')]
    public function testARunThatDidNotHappenIsTriedAgainTheNextDay(string $status): void
    {
        $now = new \DateTimeImmutable('2026-09-15 10:00:00');
        $trigger = $this->abandonedCartTrigger($now);
        $cart = $this->abandonedCart($now->modify('-3 hours'));
        foreach ($this->queue->enqueueDueAbandonedCartRuns($now) as $run) {
            $run->setStatus($status)->save($this->getPropelConnection());
        }

        self::assertNotContains($cart->getId(), $this->cartIdsFrom($this->chaseAgain($trigger, $now->modify('+1 hour'))), 'not on the same day');
        self::assertContains($cart->getId(), $this->cartIdsFrom($this->chaseAgain($trigger, $now->modify('+1 day'))));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function runsThatWroteToNobody(): array
    {
        return ['failed' => [AgentRunQueue::STATUS_FAILED], 'no budget' => [AgentRunQueue::STATUS_SKIPPED_BUDGET]];
    }

    /**
     * the queued context must carry the real customer_id and the
     * real cart contents, resolved server-side -- not just the cart_id --
     * so the agent never has to guess a customer_id from the cart_id or
     * invent placeholder items.
     */
    public function testEnqueueDueAbandonedCartRunsResolvesCustomerAndCartItems(): void
    {
        $now = new \DateTimeImmutable('2026-09-15 10:00:00');
        $agent = $this->createAgentDefinition();
        $this->createTrigger($agent, AgentTriggerType::ABANDONED_CART, conditions: '{"delay_hours": 2}', nextRunAt: $now);

        $customer = $this->factory->customer($this->factory->customerTitle());
        $cart = $this->factory->cart($customer);
        $product = $this->factory->product(
            $this->factory->category(),
            $this->factory->taxRule(),
            $this->factory->currency(),
            ['title' => 'Blue mug'],
        );
        $this->factory->cartItem($cart, $product, overrides: ['quantity' => 3.0]);
        $cart->setUpdatedAt(\DateTime::createFromImmutable($now->modify('-3 hours')))->save($this->getPropelConnection());

        $runs = $this->queue->enqueueDueAbandonedCartRuns($now);

        $context = $this->contextFor($runs, $cart->getId());
        self::assertSame($customer->getId(), $context['customer_id'], 'the real customer behind the cart, never guessed from the cart_id');
        self::assertSame(
            [['product_id' => $product->getId(), 'title' => 'Blue mug', 'quantity' => 3]],
            $context['cart_items'],
            'the real cart contents, so the agent has no reason to invent placeholder items',
        );
    }

    /**
     * a guest cart has no customer to relaunch and no tool can ever
     * resolve one — enqueuing it would only invite a guess.
     */
    public function testEnqueueDueAbandonedCartRunsSkipsGuestCart(): void
    {
        $now = new \DateTimeImmutable('2026-09-15 10:00:00');
        $agent = $this->createAgentDefinition();
        $this->createTrigger($agent, AgentTriggerType::ABANDONED_CART, conditions: '{"delay_hours": 2}', nextRunAt: $now);

        $cart = $this->factory->cart(null);
        $product = $this->factory->product($this->factory->category(), $this->factory->taxRule(), $this->factory->currency());
        $this->factory->cartItem($cart, $product);
        $cart->setUpdatedAt(\DateTime::createFromImmutable($now->modify('-3 hours')))->save($this->getPropelConnection());

        $runs = $this->queue->enqueueDueAbandonedCartRuns($now);

        self::assertNotContains($cart->getId(), $this->cartIdsFrom($runs), 'a cart with no customer attached cannot be relaunched by email');
    }

    public function testEnqueueDueAbandonedCartRunsSkipsCartConvertedToOrder(): void
    {
        $now = new \DateTimeImmutable('2026-09-15 10:00:00');
        $agent = $this->createAgentDefinition();
        $this->createTrigger($agent, AgentTriggerType::ABANDONED_CART, conditions: '{"delay_hours": 2}', nextRunAt: $now);

        $order = $this->factory->order();
        $cart = \Thelia\Model\CartQuery::create()->findPk($order->getCartId());
        $product = $this->factory->product($this->factory->category(), $this->factory->taxRule(), $this->factory->currency());
        $this->factory->cartItem($cart, $product);
        $cart->setUpdatedAt(\DateTime::createFromImmutable($now->modify('-3 hours')))->save($this->getPropelConnection());

        $runs = $this->queue->enqueueDueAbandonedCartRuns($now);

        self::assertNotContains($cart->getId(), $this->cartIdsFrom($runs), 'a cart already converted to an order is never abandoned');
    }

    /**
     * "only chase carts above a given amount" reuses
     * `min_amount`, until now only ever read for event triggers.
     */
    public function testEnqueueDueAbandonedCartRunsSkipsCartBelowMinAmount(): void
    {
        $now = new \DateTimeImmutable('2026-09-15 10:00:00');
        $agent = $this->createAgentDefinition();
        $this->createTrigger($agent, AgentTriggerType::ABANDONED_CART, conditions: '{"delay_hours": 2, "min_amount": 100}', nextRunAt: $now);

        $customer = $this->factory->customer($this->factory->customerTitle());
        $cart = $this->factory->cart($customer);
        $product = $this->factory->product($this->factory->category(), $this->factory->taxRule(), $this->factory->currency());
        $this->factory->cartItem($cart, $product, overrides: ['price' => '20.000000', 'quantity' => 1.0]);
        $cart->setUpdatedAt(\DateTime::createFromImmutable($now->modify('-3 hours')))->save($this->getPropelConnection());

        $runs = $this->queue->enqueueDueAbandonedCartRuns($now);

        self::assertNotContains($cart->getId(), $this->cartIdsFrom($runs), 'a cart under min_amount is not relaunched');
    }

    public function testEnqueueDueAbandonedCartRunsIncludesCartAboveMinAmount(): void
    {
        $now = new \DateTimeImmutable('2026-09-15 10:00:00');
        $agent = $this->createAgentDefinition();
        $this->createTrigger($agent, AgentTriggerType::ABANDONED_CART, conditions: '{"delay_hours": 2, "min_amount": 100}', nextRunAt: $now);

        $customer = $this->factory->customer($this->factory->customerTitle());
        $cart = $this->factory->cart($customer);
        $product = $this->factory->product($this->factory->category(), $this->factory->taxRule(), $this->factory->currency());
        $this->factory->cartItem($cart, $product, overrides: ['price' => '150.000000', 'quantity' => 1.0]);
        $cart->setUpdatedAt(\DateTime::createFromImmutable($now->modify('-3 hours')))->save($this->getPropelConnection());

        $runs = $this->queue->enqueueDueAbandonedCartRuns($now);

        self::assertContains($cart->getId(), $this->cartIdsFrom($runs), 'a cart above min_amount is relaunched as usual');
    }

    public function testEnqueueDueAbandonedCartRunsSkipsRecentCart(): void
    {
        $now = new \DateTimeImmutable('2026-09-15 10:00:00');
        $agent = $this->createAgentDefinition();
        $this->createTrigger($agent, AgentTriggerType::ABANDONED_CART, conditions: '{"delay_hours": 24}', nextRunAt: $now);

        $customer = $this->factory->customer($this->factory->customerTitle());
        $cart = $this->factory->cart($customer);
        $product = $this->factory->product($this->factory->category(), $this->factory->taxRule(), $this->factory->currency());
        $this->factory->cartItem($cart, $product);
        $cart->setUpdatedAt(\DateTime::createFromImmutable($now->modify('-1 hour')))->save($this->getPropelConnection());

        $runs = $this->queue->enqueueDueAbandonedCartRuns($now);

        self::assertNotContains($cart->getId(), $this->cartIdsFrom($runs), 'a cart updated inside the delay window is not abandoned yet');
    }

    public function testEnqueueDueLowStockRunsDetectsSaleElementUnderThreshold(): void
    {
        $now = new \DateTimeImmutable('2026-09-15 10:00:00');
        $agent = $this->createAgentDefinition();
        $this->createTrigger($agent, AgentTriggerType::LOW_STOCK, conditions: '{"threshold": 5}', nextRunAt: $now);

        $lowStockProduct = $this->factory->product(
            $this->factory->category(),
            $this->factory->taxRule(),
            $this->factory->currency(),
            ['baseQuantity' => 2],
        );
        $wellStockedProduct = $this->factory->product(
            $this->factory->category(),
            $this->factory->taxRule(),
            $this->factory->currency(),
            ['baseQuantity' => 50],
        );

        $runs = $this->queue->enqueueDueLowStockRuns($now);
        $pseIds = $this->pseIdsFrom($runs);

        self::assertContains($lowStockProduct->getProductSaleElementss()->getFirst()->getId(), $pseIds);
        self::assertNotContains($wellStockedProduct->getProductSaleElementss()->getFirst()->getId(), $pseIds);
    }

    public function testEnqueueDueTriggersAdvanceTheirSchedule(): void
    {
        $now = new \DateTimeImmutable('2026-09-15 10:00:00');
        $agent = $this->createAgentDefinition();
        $trigger = $this->createTrigger($agent, AgentTriggerType::LOW_STOCK, cronExpression: '0 * * * *', conditions: '{"threshold": 5}', nextRunAt: $now);

        $this->queue->enqueueDueLowStockRuns($now);

        $trigger->reload();
        self::assertEquals($now, $trigger->getLastRunAt());
        self::assertGreaterThan($now, $trigger->getNextRunAt());
    }

    private function abandonedCartTrigger(\DateTimeImmutable $now): AgentTrigger
    {
        return $this->createTrigger($this->createAgentDefinition(), AgentTriggerType::ABANDONED_CART, conditions: '{"delay_hours": 2}', nextRunAt: $now);
    }

    private function abandonedCart(\DateTimeImmutable $leftAt): \Thelia\Model\Cart
    {
        $cart = $this->factory->cart($this->factory->customer($this->factory->customerTitle()));
        $product = $this->factory->product($this->factory->category(), $this->factory->taxRule(), $this->factory->currency());
        $this->factory->cartItem($cart, $product);
        $this->leaveAt($cart, $leftAt);

        return $cart;
    }

    private function leaveAt(\Thelia\Model\Cart $cart, \DateTimeImmutable $leftAt): void
    {
        $cart->clearCartItems();
        $cart->setUpdatedAt(\DateTime::createFromImmutable($leftAt))->save($this->getPropelConnection());
    }

    /**
     * @return AgentRun[]
     */
    private function chaseAgain(AgentTrigger $trigger, \DateTimeImmutable $now): array
    {
        $trigger->setNextRunAt(\DateTime::createFromImmutable($now))->save($this->getPropelConnection());

        return $this->queue->enqueueDueAbandonedCartRuns($now);
    }

    /**
     * @param AgentRun[] $runs
     *
     * @return list<int>
     */
    private function cartIdsFrom(array $runs): array
    {
        return array_map(
            static fn ($run) => json_decode($run->getContext(), true, flags: \JSON_THROW_ON_ERROR)['cart_id'],
            $runs,
        );
    }

    /**
     * @param AgentRun[] $runs
     *
     * @return array<string, mixed>
     */
    private function contextFor(array $runs, int $cartId): array
    {
        foreach ($runs as $run) {
            $context = json_decode($run->getContext(), true, flags: \JSON_THROW_ON_ERROR);
            if ($context['cart_id'] === $cartId) {
                return $context;
            }
        }

        self::fail(\sprintf('No queued run found for cart_id %d', $cartId));
    }

    /**
     * @param AgentRun[] $runs
     *
     * @return list<int>
     */
    private function pseIdsFrom(array $runs): array
    {
        return array_map(
            static fn ($run) => json_decode($run->getContext(), true, flags: \JSON_THROW_ON_ERROR)['product_sale_elements_id'],
            $runs,
        );
    }

    private function createAgentDefinition(bool $enabled = true): AgentDefinition
    {
        $definition = new AgentDefinition();
        $definition
            ->setCode('agent-'.uniqid())
            ->setTitle('Test agent')
            ->setEnabled($enabled ? 1 : 0)
            ->save($this->getPropelConnection());

        return $definition;
    }

    private function createTrigger(
        AgentDefinition $agent,
        string $type,
        ?string $eventName = null,
        ?string $cronExpression = null,
        ?string $conditions = null,
        bool $enabled = true,
        ?\DateTimeInterface $nextRunAt = null,
    ): AgentTrigger {
        $trigger = new AgentTrigger();
        $trigger
            ->setAgentDefinitionId($agent->getId())
            ->setType($type)
            ->setEventName($eventName)
            ->setCronExpression($cronExpression)
            ->setConditions($conditions)
            ->setEnabled($enabled ? 1 : 0)
            ->setNextRunAt($nextRunAt)
            ->save($this->getPropelConnection());

        return $trigger;
    }
}
