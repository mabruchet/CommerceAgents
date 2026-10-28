<?php

declare(strict_types=1);

namespace CommerceAgents\Tests\Support;

use CommerceAgents\Service\Locale\AssistantLocaleResolver;
use CommerceAgents\Service\Locale\SiteDefaultLocaleProviderInterface;
use CommerceAgents\Service\Transparency\EmailFooter;
use Symfony\Component\HttpFoundation\RequestStack;
use Thelia\Core\Translation\Translator;

final class EmailFooterFactory
{
    public static function create(string $siteLocale = 'en_US', ?Translator $translator = null): EmailFooter
    {
        $provider = new class($siteLocale) implements SiteDefaultLocaleProviderInterface {
            public function __construct(private readonly string $locale)
            {
            }

            public function defaultLocale(): string
            {
                return $this->locale;
            }
        };

        return new EmailFooter($translator ?? new Translator(new RequestStack()), new AssistantLocaleResolver($provider));
    }
}
