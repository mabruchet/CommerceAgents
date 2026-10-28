<?php

declare(strict_types=1);

namespace CommerceAgents\Service\Transparency;

use CommerceAgents\CommerceAgents;
use Thelia\Core\Translation\Translator;
use Thelia\Domain\Ai\AiUsageRegistryInterface;

/**
 * The notice "you are talking with an AI" (AI Act, article 50(1)) of every screen where a person reads the assistant.
 *
 * The core lets the merchant turn the notice off per usage; this module does not follow that choice: the notice is
 * always shown. It takes the wording of the core when the core gives one, and its own translated wording otherwise
 * (notice turned off, usage inactive, language the core has no translation for).
 */
final readonly class ChatNotice
{
    /** Same key as the notice of the core, so the wording stays the same in the languages both translate. */
    public const NOTICE = 'You are talking with an AI assistant. Its answers can contain mistakes.';

    public function __construct(
        private AiUsageRegistryInterface $usages,
        private Translator $translator,
    ) {
    }

    public function forUsage(string $usageId, ?string $locale = null): string
    {
        $own = $this->translator->trans(self::NOTICE, [], CommerceAgents::DOMAIN_NAME, $locale);

        try {
            $core = $this->usages->transparencyNotice($usageId, $locale);
        } catch (\Throwable) {
            // A failure of the core must never take the notice away.
            return $own;
        }

        // The core returns its key untouched in a language it does not translate: the module's translation wins then.
        if ($core !== null && $core !== '' && ($core !== self::NOTICE || $own === self::NOTICE)) {
            return $core;
        }

        return $own;
    }
}
