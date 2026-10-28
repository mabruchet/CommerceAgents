<?php

declare(strict_types=1);

namespace CommerceAgents\Service\Approval;

use Thelia\Core\Security\SecurityContext;
use Thelia\Domain\Ai\Tool\AiToolApprovalServiceInterface;
use Thelia\Model\Admin;

/**
 * A proposal shows a summary and a before/after of the data it touches: an administrator sees it only when he holds
 * the right of the tool that made it, read now, as the approval console of the core shows it. Holding the right to
 * view the module is not enough.
 */
final readonly class ApprovalVisibility
{
    public function __construct(
        private AiToolApprovalServiceInterface $approvals,
        private SecurityContext $securityContext,
    ) {
    }

    /**
     * @param list<ToolApprovalEntry> $entries
     *
     * @return list<ToolApprovalEntry>
     */
    public function visibleTo(int $adminId, array $entries): array
    {
        return array_values(array_filter(
            $entries,
            fn (ToolApprovalEntry $entry): bool => null !== $this->approvals->viewFor($adminId, $entry->id),
        ));
    }

    /**
     * @param list<ToolApprovalEntry> $entries
     *
     * @return list<ToolApprovalEntry> none when nobody is logged in
     */
    public function visibleToCurrentAdmin(array $entries): array
    {
        $admin = $this->securityContext->getAdminUser();

        return $admin instanceof Admin ? $this->visibleTo($admin->getId(), $entries) : [];
    }
}
