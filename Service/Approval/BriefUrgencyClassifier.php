<?php

declare(strict_types=1);

namespace CommerceAgents\Service\Approval;

/**
 * An approval of the core has no urgency column: this infers the Brief's "now" vs "watch" bucket from the tool that
 * proposed it. A stock change is time-sensitive by nature (a stockout is a lost sale before anyone reopens the BO);
 * a low-rated review risks a public reply left hanging. Everything else defaults to "watch" so "now" stays
 * genuinely urgent instead of catching every pending item.
 */
final class BriefUrgencyClassifier
{
    public const NOW = 'now';
    public const WATCH = 'watch';

    private const LOW_RATING_THRESHOLD = 2;

    public static function classify(string $toolName, ?int $reviewRating): string
    {
        return match (true) {
            \in_array($toolName, ['commerceagents_update_stock', 'commerceagents_propose_restock'], true) => self::NOW,
            'commerceagents_draft_review_reply' === $toolName && $reviewRating !== null && $reviewRating <= self::LOW_RATING_THRESHOLD => self::NOW,
            default => self::WATCH,
        };
    }
}
