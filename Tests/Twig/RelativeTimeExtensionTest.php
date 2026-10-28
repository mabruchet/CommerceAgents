<?php

declare(strict_types=1);

namespace CommerceAgents\Tests\Twig;

use CommerceAgents\Twig\RelativeTimeExtension;
use Symfony\Component\HttpFoundation\RequestStack;
use Thelia\Core\Translation\Translator;
use Thelia\Test\IntegrationTestCase;

final class RelativeTimeExtensionTest extends IntegrationTestCase
{
    private function extension(): RelativeTimeExtension
    {
        return new RelativeTimeExtension(new Translator(new RequestStack()), new \DateTimeImmutable('2026-10-28 12:00:00'));
    }

    public function testTheFilterIsRegisteredUnderTheNameTheTemplatesUse(): void
    {
        $names = array_map(static fn ($filter): string => $filter->getName(), $this->extension()->getFilters());

        $this->assertContains('relative_time', $names);
    }

    public function testNullAndUnparsableDatesGiveAnEmptyString(): void
    {
        $this->assertSame('', $this->extension()->relativeTime(null));
        $this->assertSame('', $this->extension()->relativeTime(''));
        $this->assertSame('', $this->extension()->relativeTime('not a date'));
    }

    public function testEnglishUnits(): void
    {
        $extension = $this->extension();

        $this->assertSame('just now', $extension->relativeTime(new \DateTimeImmutable('2026-10-28 11:59:30'), 'en_US'));
        $this->assertSame('5 min ago', $extension->relativeTime(new \DateTimeImmutable('2026-10-28 11:55:00'), 'en_US'));
        $this->assertSame('3 h ago', $extension->relativeTime(new \DateTime('2026-10-28 09:00:00'), 'en_US'));
        $this->assertSame('2 d ago', $extension->relativeTime('2026-10-26 12:00:00', 'en_US'));
    }

    public function testFutureDateCountsAsJustNow(): void
    {
        $this->assertSame('just now', $this->extension()->relativeTime(new \DateTimeImmutable('2026-10-29 12:00:00'), 'en_US'));
    }

    public function testFrenchOutputComesFromTheCatalogOfTheModule(): void
    {
        $extension = new RelativeTimeExtension(static::getContainer()->get(Translator::class), new \DateTimeImmutable('2026-10-28 12:00:00'));

        $this->assertSame('il y a 3 h', $extension->relativeTime(new \DateTimeImmutable('2026-10-28 09:00:00'), 'fr_FR'));
    }
}
