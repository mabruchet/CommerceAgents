<?php

declare(strict_types=1);

namespace CommerceAgents\Tests\Support;

use CommerceAgents\Service\Locale\SiteDefaultLocaleProviderInterface;

final class FakeSiteDefaultLocaleProvider implements SiteDefaultLocaleProviderInterface
{
    public function __construct(private readonly string $locale = 'fr_FR')
    {
    }

    public function defaultLocale(): string
    {
        return $this->locale;
    }
}
