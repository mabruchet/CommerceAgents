<?php

declare(strict_types=1);

namespace CommerceAgents\Tests\Support;

use Thelia\Core\Translation\Translator;

/**
 * For a TestCase: a translator that answers from the module's own I18n files, the way Thelia does at runtime
 * (the English text is the key, a missing entry returns the key itself).
 */
trait ModuleCatalogues
{
    /** @var array<string, array<string, string>> */
    private static array $moduleCatalogues = [];

    private function moduleTranslator(): Translator
    {
        $translator = $this->createMock(Translator::class);
        $translator->method('trans')->willReturnCallback(
            static fn (?string $id, array $parameters = [], ?string $domain = null, ?string $locale = null): string => strtr(
                self::moduleCatalogue($locale)[$id] ?? (string) $id,
                $parameters,
            ),
        );

        return $translator;
    }

    /**
     * @return array<string, string>
     */
    private static function moduleCatalogue(?string $locale): array
    {
        $locale = \in_array($locale, ['fr_FR', 'es_ES', 'it_IT'], true) ? $locale : 'en_US';

        return self::$moduleCatalogues[$locale] ??= require \dirname(__DIR__, 2).'/I18n/'.$locale.'.php';
    }
}
