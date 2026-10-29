<?php

declare(strict_types=1);

namespace CommerceAgents\Tests\Service;

use CommerceAgents\Agent\AgentRuntime;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Thelia\Domain\Ai\AiAudience;
use Thelia\Domain\Ai\AiCapability;
use Thelia\Domain\Ai\AiTransparency;
use Thelia\Domain\Ai\AiUsageRegistryInterface;
use Thelia\Domain\Ai\Guardrail\GuardrailMode;
use Thelia\Domain\Ai\Service\AiRateLimiter;
use Thelia\Test\IntegrationTestCase;

/**
 * What the module tells the core it will do with a model: the registry of the
 * core, not the attributes alone, is the proof the kernel found them.
 */
final class AiUsageDeclarationTest extends IntegrationTestCase
{
    public function testTheCoreRegistryKnowsTheThreeUsagesOfTheModule(): void
    {
        $registry = $this->getService(AiUsageRegistryInterface::class);

        $ids = array_map(static fn ($usage): string => $usage->id, array_filter(
            $registry->all(),
            static fn ($usage): bool => $usage->module() === 'commerceagents',
        ));
        sort($ids);

        $this->assertSame(['commerceagents.agent_run', 'commerceagents.merchant_assistant', 'commerceagents.shopping_assistant'], $ids);
    }

    public function testTheAudiencesFollowTheContract(): void
    {
        $registry = $this->getService(AiUsageRegistryInterface::class);

        $shopping = $registry->get(AgentRuntime::SHOPPING_USAGE);
        $this->assertSame(AiAudience::Public, $shopping->audience);
        $this->assertSame(AiTransparency::Interactive, $shopping->transparency);
        $this->assertTrue($shopping->requires(AiCapability::Tools));
        $this->assertTrue($shopping->requires(AiCapability::Streaming));
        $this->assertSame(['mistral_moderation'], array_keys($shopping->guardrails));

        $this->assertSame(AiAudience::Admin, $registry->get(AgentRuntime::MERCHANT_USAGE)->audience);
        // An audience `system` is offered no tool by the registry of the core: a run acts for the administrator who started it.
        $this->assertSame(AiAudience::Admin, $registry->get(AgentRuntime::RUN_USAGE)->audience);
    }

    /**
     * Without a Mistral connection, a blocking moderation would refuse every message of the public chat: it is
     * declared to annotate, and the merchant switches it to block once the connection is in place.
     */
    public function testThePublicChatDeclaresAnAnnotatingModeration(): void
    {
        $shopping = $this->getService(AiUsageRegistryInterface::class)->get(AgentRuntime::SHOPPING_USAGE);

        $this->assertSame(['mistral_moderation' => GuardrailMode::Annotate], $shopping->guardrails);
    }

    public function testThePublicChatStaysInactiveUntilTheMerchantGivesItABudget(): void
    {
        $registry = $this->getService(AiUsageRegistryInterface::class);

        $this->assertFalse($registry->isActive(AgentRuntime::SHOPPING_USAGE));
    }

    /**
     * The pace of a visitor is the one of the limiter of the core, in process: it needs neither nginx nor any
     * server rule. The public chat is declared for the public audience, so the narrowest default applies to it.
     */
    public function testAVisitorOfThePublicChatIsRateLimitedWithoutAnyWebServerRule(): void
    {
        $audience = $this->getService(AiUsageRegistryInterface::class)->get(AgentRuntime::SHOPPING_USAGE)->audience;
        $limiter = new AiRateLimiter(new ArrayAdapter());
        [$perMinute] = AiRateLimiter::DEFAULTS[$audience->value];

        $this->assertNotNull($perMinute, 'the public chat must have a pace limit by default');
        for ($call = 1; $call <= $perMinute; ++$call) {
            $this->assertNull($limiter->consume(AgentRuntime::SHOPPING_USAGE, 'visitor-a', $audience, null, null), 'call '.$call);
        }

        $this->assertInstanceOf(\DateTimeImmutable::class, $limiter->consume(AgentRuntime::SHOPPING_USAGE, 'visitor-a', $audience, null, null));
        $this->assertNull($limiter->consume(AgentRuntime::SHOPPING_USAGE, 'visitor-b', $audience, null, null), 'another visitor has its own window');
    }
}
