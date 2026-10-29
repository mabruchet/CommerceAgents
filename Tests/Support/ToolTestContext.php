<?php

declare(strict_types=1);

namespace CommerceAgents\Tests\Support;

use Thelia\Domain\Ai\AiActor;
use Thelia\Domain\Ai\Tool\AiToolContext;

/**
 * The tool context the registry of the core hands to a tool, for the tests that call a tool directly.
 */
final class ToolTestContext
{
    private function __construct()
    {
    }

    public static function admin(int $adminId = 1, string $locale = 'fr_FR', string $usageId = 'commerceagents.merchant_assistant'): AiToolContext
    {
        return new AiToolContext(AiActor::admin($adminId), $usageId, null, $locale);
    }

    /**
     * Same named arguments as the former ToolContext, for the tests written before the registry.
     */
    public static function legacy(bool $isAdmin = false, ?int $adminId = null, ?int $customerId = null, string $locale = 'fr_FR'): AiToolContext
    {
        if ($isAdmin) {
            return self::admin($adminId ?? 1, $locale);
        }

        return null !== $customerId
            ? new AiToolContext(AiActor::customer($customerId), 'commerceagents.shopping_assistant', null, $locale)
            : self::visitor($locale);
    }

    public static function visitor(string $locale = 'fr_FR', string $usageId = 'commerceagents.shopping_assistant'): AiToolContext
    {
        return new AiToolContext(AiActor::visitor('session-test'), $usageId, null, $locale);
    }
}
