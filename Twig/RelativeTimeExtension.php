<?php

declare(strict_types=1);

namespace CommerceAgents\Twig;

use CommerceAgents\CommerceAgents;
use Thelia\Core\Translation\Translator;
use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;

/**
 * `relative_time` of the agent pages: "3 h ago", translated, from a date or a
 * date string. Works without a request (the locale is the one the translator
 * resolves, or the one given).
 */
final class RelativeTimeExtension extends AbstractExtension
{
    public function __construct(
        private readonly Translator $translator,
        private readonly ?\DateTimeImmutable $now = null,
    ) {
    }

    public function getFilters(): array
    {
        return [new TwigFilter('relative_time', $this->relativeTime(...))];
    }

    public function relativeTime(\DateTimeInterface|string|null $date, ?string $locale = null): string
    {
        if ($date === null || $date === '') {
            return '';
        }

        try {
            $moment = $date instanceof \DateTimeInterface ? \DateTimeImmutable::createFromInterface($date) : new \DateTimeImmutable($date);
        } catch (\Exception) {
            return '';
        }

        $seconds = max(0, ($this->now ?? new \DateTimeImmutable())->getTimestamp() - $moment->getTimestamp());

        return match (true) {
            $seconds < 60 => $this->translator->trans('just now', [], CommerceAgents::DOMAIN_NAME, $locale),
            $seconds < 3600 => $this->translator->trans('%count% min ago', ['%count%' => intdiv($seconds, 60)], CommerceAgents::DOMAIN_NAME, $locale),
            $seconds < 86400 => $this->translator->trans('%count% h ago', ['%count%' => intdiv($seconds, 3600)], CommerceAgents::DOMAIN_NAME, $locale),
            default => $this->translator->trans('%count% d ago', ['%count%' => intdiv($seconds, 86400)], CommerceAgents::DOMAIN_NAME, $locale),
        };
    }
}
