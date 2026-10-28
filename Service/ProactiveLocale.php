<?php

declare(strict_types=1);

namespace CommerceAgents\Service;

/**
 * Proactive scenario messages are fixed texts of the module's I18n catalogues
 * (never written by the LLM). Only 4 locales are translated today (MYO-274):
 * if neither the visitor's locale nor the site's default language is covered,
 * English is used — not French — since it is the language most likely to be
 * understood on a store that is configured in neither.
 */
final class ProactiveLocale
{
    private const SUPPORTED = ['fr', 'en', 'es', 'it'];
    private const ULTIMATE_FALLBACK = 'en';
    private const CATALOGUE_LOCALES = ['fr' => 'fr_FR', 'en' => 'en_US', 'es' => 'es_ES', 'it' => 'it_IT'];

    private function __construct()
    {
    }

    public static function group(string $locale, string $siteDefaultLocale): string
    {
        $prefix = self::prefixOf($locale);
        if (\in_array($prefix, self::SUPPORTED, true)) {
            return $prefix;
        }

        $sitePrefix = self::prefixOf($siteDefaultLocale);

        return \in_array($sitePrefix, self::SUPPORTED, true) ? $sitePrefix : self::ULTIMATE_FALLBACK;
    }

    /**
     * The locale of the module catalogue to translate a proactive message with.
     */
    public static function catalogueLocale(string $locale, string $siteDefaultLocale): string
    {
        return self::CATALOGUE_LOCALES[self::group($locale, $siteDefaultLocale)];
    }

    private static function prefixOf(string $locale): string
    {
        return strtolower(substr($locale, 0, 2));
    }
}
