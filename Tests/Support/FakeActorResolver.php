<?php

declare(strict_types=1);

namespace CommerceAgents\Tests\Support;

use Thelia\Domain\Ai\AiActor;
use Thelia\Domain\Ai\AiActorResolverInterface;
use Thelia\Domain\Ai\AiAudience;

final class FakeActorResolver implements AiActorResolverInterface
{
    public ?AiAudience $askedFor = null;

    private AiActor $actor;

    public function __construct(?AiActor $actor = null)
    {
        $this->actor = $actor ?? AiActor::visitor('session-test');
    }

    public function resolve(?AiAudience $audience = null): AiActor
    {
        $this->askedFor = $audience;

        return $this->actor;
    }
}
