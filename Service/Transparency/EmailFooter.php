<?php

declare(strict_types=1);

namespace CommerceAgents\Service\Transparency;

use CommerceAgents\CommerceAgents;
use CommerceAgents\Service\Locale\AssistantLocaleResolver;
use Thelia\Core\Translation\Translator;

/**
 * The line "written with the help of an AI" the code adds to every e-mail an agent wrote, whatever its content says.
 * It does not depend on any setting.
 */
final readonly class EmailFooter
{
    public const LINE = 'This message was written with the help of an AI.';

    public function __construct(
        private Translator $translator,
        private AssistantLocaleResolver $localeResolver,
    ) {
    }

    public function line(?string $locale = null): string
    {
        return $this->translator->trans(self::LINE, [], CommerceAgents::DOMAIN_NAME, $locale ?? $this->localeResolver->siteDefault());
    }

    public function appendToText(string $body, ?string $locale = null): string
    {
        return rtrim($body)."\n\n-- \n".$this->line($locale);
    }

    public function html(string $body, ?string $locale = null): string
    {
        return '<div>'.nl2br(htmlspecialchars(rtrim($body), \ENT_QUOTES | \ENT_SUBSTITUTE, 'UTF-8')).'</div>'
            .'<hr><p><small data-ai-footer="true">'.htmlspecialchars($this->line($locale), \ENT_QUOTES | \ENT_SUBSTITUTE, 'UTF-8').'</small></p>';
    }
}
