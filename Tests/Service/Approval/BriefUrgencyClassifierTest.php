<?php

declare(strict_types=1);

namespace CommerceAgents\Tests\Service\Approval;

use CommerceAgents\Service\Approval\BriefUrgencyClassifier;
use PHPUnit\Framework\TestCase;

final class BriefUrgencyClassifierTest extends TestCase
{
    public function testStockChangesAreAlwaysNow(): void
    {
        self::assertSame(BriefUrgencyClassifier::NOW, BriefUrgencyClassifier::classify('commerceagents_update_stock', null));
        self::assertSame(BriefUrgencyClassifier::NOW, BriefUrgencyClassifier::classify('commerceagents_update_stock', 5));
    }

    public function testPriceChangesDefaultToWatch(): void
    {
        self::assertSame(BriefUrgencyClassifier::WATCH, BriefUrgencyClassifier::classify('commerceagents_update_price', null));
    }

    public function testLowRatedReviewsAreNow(): void
    {
        self::assertSame(BriefUrgencyClassifier::NOW, BriefUrgencyClassifier::classify('commerceagents_draft_review_reply', 1));
        self::assertSame(BriefUrgencyClassifier::NOW, BriefUrgencyClassifier::classify('commerceagents_draft_review_reply', 2));
    }

    public function testHighlyRatedOrRatinglessReviewsAreWatch(): void
    {
        self::assertSame(BriefUrgencyClassifier::WATCH, BriefUrgencyClassifier::classify('commerceagents_draft_review_reply', 3));
        self::assertSame(BriefUrgencyClassifier::WATCH, BriefUrgencyClassifier::classify('commerceagents_draft_review_reply', 5));
        self::assertSame(BriefUrgencyClassifier::WATCH, BriefUrgencyClassifier::classify('commerceagents_draft_review_reply', null));
    }

    public function testRestockProposalsAreNow(): void
    {
        self::assertSame(BriefUrgencyClassifier::NOW, BriefUrgencyClassifier::classify('commerceagents_propose_restock', null));
    }

    public function testUnknownToolsDefaultToWatch(): void
    {
        self::assertSame(BriefUrgencyClassifier::WATCH, BriefUrgencyClassifier::classify('commerceagents_apply_coupon_to_order', null));
    }
}
