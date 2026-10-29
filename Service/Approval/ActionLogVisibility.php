<?php

declare(strict_types=1);

namespace CommerceAgents\Service\Approval;

use CommerceAgents\Agent\AgentRuntime;
use Symfony\Contracts\Service\ResetInterface;
use Thelia\Core\Security\SecurityContext;
use Thelia\Domain\Ai\AiActor;
use Thelia\Domain\Ai\Tool\AiToolContext;
use Thelia\Domain\Ai\Tool\AiToolRegistryInterface;
use Thelia\Model\Admin;

/**
 * An action log row holds what an agent sent to a tool (arguments) and what the tool answered when it failed
 * (error), produced with the rights of the administrator who made the agent act. It follows the rule of the approval
 * console of the core: an administrator reads it only when he holds, now, the right the tool declares. A tool that
 * is unknown, or that declares no administrator right, is hidden from everyone: nothing grants it.
 */
final class ActionLogVisibility implements ResetInterface
{
    /** @var array<string, bool> Verdicts of the current request or run: the kernel resets them between two of a long-lived worker. */
    private array $verdicts = [];

    public function __construct(
        private readonly AiToolRegistryInterface $toolRegistry,
        private readonly SecurityContext $securityContext,
    ) {
    }

    public function reset(): void
    {
        $this->verdicts = [];
    }

    public function visibleToCurrentAdmin(string $toolName): bool
    {
        $admin = $this->securityContext->getAdminUser();

        return $admin instanceof Admin && $this->visibleTo($admin->getId(), $toolName);
    }

    public function visibleTo(int $adminId, string $toolName): bool
    {
        $key = $adminId.':'.$toolName;

        // The registry offers a tool only to an administrator who holds its right, read from the database when the
        // verdict is first asked: it is then kept until reset(), so a right withdrawn later counts from the next reset.
        return $this->verdicts[$key] ??= [] !== $this->toolRegistry
            ->offer(new AiToolContext(AiActor::admin($adminId), AgentRuntime::RUN_USAGE), [$toolName])
            ->definitions;
    }
}
