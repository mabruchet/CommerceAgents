<?php

declare(strict_types=1);

namespace CommerceAgents\Service\Merchant;

use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Domain\Ai\Tool\Exception\AiStaleChangeException;
use Thelia\Domain\Ai\Tool\Exception\AiToolFailedException;
use Thelia\Model\CurrencyQuery;
use Thelia\Model\ProductPriceQuery;
use Thelia\Model\ProductSaleElementsQuery;

/**
 * What the approved price and stock tools read and write on one variant. Both sides go through here so a
 * proposal and its application describe the variant the same way: the proposal records what it saw, the
 * application refuses to write when the variant no longer looks like that.
 *
 * The write goes through the event of the back office, which carries every field of the variant and writes
 * them all: it starts from the current values and changes only what the approval allows.
 */
final readonly class VariantChanges
{
    public const TARGET_PREFIX = 'product_sale_elements:';

    private const QUANTITY_EPSILON = 0.001;

    public function __construct(
        private PseUpdateEventBuilder $eventBuilder,
        private EventDispatcherInterface $eventDispatcher,
    ) {
    }

    public static function target(int $pseId): string
    {
        return self::TARGET_PREFIX.$pseId;
    }

    public static function pseIdOf(string $target): int
    {
        return (int) substr($target, \strlen(self::TARGET_PREFIX));
    }

    /**
     * A decimal string with six decimals, the scale of the column: "14.9" and "14.90" are the same price.
     */
    public static function normalize(string $decimal): string
    {
        [$integer, $fraction] = array_pad(explode('.', $decimal, 2), 2, '');
        $integer = ltrim($integer, '0');

        return ('' === $integer ? '0' : $integer).'.'.str_pad(substr($fraction, 0, 6), 6, '0');
    }

    /**
     * @phpstan-impure reads the database: two calls around a write do not return the same value
     *
     * @return array{pseRef: string, price: string, promoPrice: string, promo: bool, currency: string}|null null when the variant or its price in the default currency is missing
     */
    public function price(int $pseId): ?array
    {
        $pse = ProductSaleElementsQuery::create()->findPk($pseId);
        $currency = CurrencyQuery::create()->filterByByDefault(true)->findOne();

        if (null === $pse || null === $currency) {
            return null;
        }

        $row = ProductPriceQuery::create()
            ->filterByProductSaleElementsId($pseId)
            ->filterByCurrencyId($currency->getId())
            ->findOne();

        if (null === $row) {
            return null;
        }

        return [
            'pseRef' => (string) $pse->getRef(),
            'price' => self::normalize((string) $row->getPrice()),
            'promoPrice' => self::normalize((string) $row->getPromoPrice()),
            'promo' => (bool) $pse->getPromo(),
            'currency' => (string) $currency->getCode(),
        ];
    }

    /**
     * @return array{pseRef: string, quantity: float}|null
     */
    public function stock(int $pseId): ?array
    {
        $pse = ProductSaleElementsQuery::create()->findPk($pseId);

        return null === $pse ? null : ['pseRef' => (string) $pse->getRef(), 'quantity' => (float) $pse->getQuantity()];
    }

    /**
     * @param array<string, mixed> $before the price, promo price and promo flag the proposal saw
     * @param array<string, mixed> $after  the price and promo price to write
     *
     * @throws AiStaleChangeException when the variant no longer looks like `$before`
     * @throws AiToolFailedException  when the stored price is not the one asked for
     */
    public function applyPrice(int $pseId, array $before, array $after): void
    {
        $current = $this->price($pseId) ?? throw new AiStaleChangeException('The variant or its price in the default currency no longer exists.');

        foreach (['price', 'promoPrice'] as $field) {
            if (!isset($before[$field]) || $current[$field] !== self::normalize((string) $before[$field])) {
                throw new AiStaleChangeException('The price changed since the proposal.');
            }
        }

        if (!isset($before['promo']) || $current['promo'] !== (bool) $before['promo']) {
            throw new AiStaleChangeException('The promotion flag changed since the proposal.');
        }

        $event = $this->eventBuilder->buildForCurrentValues($pseId);
        $event->setPrice((float) $after['price']);
        $event->setSalePrice((float) ($after['promoPrice'] ?? $before['promoPrice']));
        $this->eventDispatcher->dispatch($event, TheliaEvents::PRODUCT_UPDATE_PRODUCT_SALE_ELEMENT);

        $stored = $this->price($pseId);

        if (null === $stored || $stored['price'] !== self::normalize((string) $after['price']) || $stored['promoPrice'] !== self::normalize((string) ($after['promoPrice'] ?? $before['promoPrice']))) {
            throw new AiToolFailedException('The price could not be stored exactly: nothing was changed.');
        }
    }

    /**
     * @param array<string, mixed> $before the stock the proposal saw
     * @param array<string, mixed> $after  the stock to write
     *
     * @throws AiStaleChangeException when the stock no longer is what the proposal saw
     */
    public function applyStock(int $pseId, array $before, array $after): void
    {
        $current = $this->stock($pseId) ?? throw new AiStaleChangeException('The variant no longer exists.');

        if (!isset($before['quantity']) || abs($current['quantity'] - (float) $before['quantity']) > self::QUANTITY_EPSILON) {
            throw new AiStaleChangeException('The stock changed since the proposal.');
        }

        $event = $this->eventBuilder->buildForCurrentValues($pseId);
        $event->setQuantity((float) $after['quantity']);
        $this->eventDispatcher->dispatch($event, TheliaEvents::PRODUCT_UPDATE_PRODUCT_SALE_ELEMENT);
    }
}
