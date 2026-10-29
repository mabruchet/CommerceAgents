<?php

declare(strict_types=1);

namespace CommerceAgents\Tests\Service\Approval;

use CommerceAgents\Service\Approval\ActionLogVisibility;
use CommerceAgents\Tests\Support\FakeAiToolRegistry;
use PHPUnit\Framework\TestCase;
use Symfony\Contracts\Service\ResetInterface;
use Thelia\Core\Security\SecurityContext;

final class ActionLogVisibilityTest extends TestCase
{
    public function testAVerdictIsAskedToTheRegistryOnlyOncePerAdministratorAndTool(): void
    {
        $registry = new FakeAiToolRegistry();
        $visibility = new ActionLogVisibility($registry, $this->createStub(SecurityContext::class));

        $visibility->visibleTo(7, 'some_tool');
        $visibility->visibleTo(7, 'some_tool');

        $this->assertCount(1, $registry->offeredFor);
    }

    public function testResettingForgetsTheVerdictsSoALongLivedProcessReadsTheRightsAgain(): void
    {
        $registry = new FakeAiToolRegistry();
        $visibility = new ActionLogVisibility($registry, $this->createStub(SecurityContext::class));
        $this->assertInstanceOf(ResetInterface::class, $visibility);

        $visibility->visibleTo(7, 'some_tool');
        $visibility->reset();
        $visibility->visibleTo(7, 'some_tool');

        $this->assertCount(2, $registry->offeredFor);
    }
}
