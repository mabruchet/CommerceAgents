<?php

declare(strict_types=1);

namespace CommerceAgents\Tests\Service\Proactive;

use CommerceAgents\Service\Proactive\CouponConditionLabel;
use CommerceAgents\Tests\Support\ModuleCatalogues;
use PHPUnit\Framework\TestCase;

final class CouponConditionLabelTest extends TestCase
{
    use ModuleCatalogues;

    private const NOW = '2026-10-28 12:00:00';

    /**
     * @param array{shortDescription: string, expirationDate?: ?string} $coupon
     */
    private function label(array $coupon, string $locale = 'en_US'): ?string
    {
        return (new CouponConditionLabel($this->moduleTranslator()))->for($coupon, $locale, new \DateTimeImmutable(self::NOW));
    }

    public function testNothingToSayWhenThereIsNeitherConditionNorEndDate(): void
    {
        $this->assertNull($this->label(['shortDescription' => '']));
    }

    public function testTheConditionAloneIsKeptWhenTheCouponHasNoEndDate(): void
    {
        $this->assertSame('From 50€', $this->label(['shortDescription' => 'From 50€', 'expirationDate' => null]));
    }

    public function testTheEndDateIsShownInTheVisitorLanguage(): void
    {
        $coupon = ['shortDescription' => 'Dès 50€', 'expirationDate' => '2026-12-31'];

        $this->assertSame('Dès 50€ Valable jusqu\'au 31 décembre 2026.', $this->label($coupon, 'fr_FR'));
        $this->assertSame('Dès 50€ Valid until December 31, 2026.', $this->label($coupon, 'en_US'));
    }

    public function testAnEndDateMoreThanFiveYearsAwayIsNotADeadline(): void
    {
        $this->assertNull($this->label(['shortDescription' => '', 'expirationDate' => '2099-12-31']));
    }

    public function testAnUnreadableDateIsIgnored(): void
    {
        $this->assertSame('From 50€', $this->label(['shortDescription' => 'From 50€', 'expirationDate' => 'not a date']));
    }
}
