<?php

declare(strict_types=1);

namespace CommerceAgents\Service\Proactive;

use CommerceAgents\CommerceAgents;
use Thelia\Core\Translation\Translator;

/**
 * The small print under a coupon in a proactive message: the condition written in the coupon, then its end date.
 * The end date is always shown when the coupon has one, so the visitor never has to guess how long an offer lasts
 * (directive 2005/29/EC, annex I point 7). A date more than five years away is no practical deadline and is left out.
 */
final readonly class CouponConditionLabel
{
    private const FAR_FUTURE = 'P5Y';

    public function __construct(
        private Translator $translator,
    ) {
    }

    /**
     * @param array{shortDescription: string, expirationDate?: ?string} $coupon
     */
    public function for(array $coupon, ?string $locale, \DateTimeImmutable $now = new \DateTimeImmutable()): ?string
    {
        $parts = [];
        if ($coupon['shortDescription'] !== '') {
            $parts[] = $coupon['shortDescription'];
        }

        $end = $this->endDate($coupon['expirationDate'] ?? null, $now);
        if ($end !== null) {
            $parts[] = $this->translator->trans('Valid until %date%.', ['%date%' => $this->format($end, $locale)], CommerceAgents::DOMAIN_NAME, $locale);
        }

        return $parts === [] ? null : implode(' ', $parts);
    }

    private function endDate(?string $expirationDate, \DateTimeImmutable $now): ?\DateTimeImmutable
    {
        if ($expirationDate === null || $expirationDate === '') {
            return null;
        }

        try {
            $end = new \DateTimeImmutable($expirationDate);
        } catch (\Exception) {
            return null;
        }

        return $end > $now->add(new \DateInterval(self::FAR_FUTURE)) ? null : $end;
    }

    private function format(\DateTimeImmutable $date, ?string $locale): string
    {
        if (!class_exists(\IntlDateFormatter::class)) {
            return $date->format('Y-m-d');
        }

        $formatter = new \IntlDateFormatter($locale ?? 'en_US', \IntlDateFormatter::LONG, \IntlDateFormatter::NONE, $date->getTimezone()->getName());

        return $formatter->format($date) ?: $date->format('Y-m-d');
    }
}
