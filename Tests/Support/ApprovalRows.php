<?php

declare(strict_types=1);

namespace CommerceAgents\Tests\Support;

use Thelia\Model\AiToolApproval;

/**
 * A row of `ai_tool_approval` as the core stores it after a proposal, for the tests of the screens that only read it.
 */
final class ApprovalRows
{
    /**
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     */
    public static function create(string $toolName, string $target, array $before = [], array $after = [], string $status = 'pending', ?string $correlationId = null): AiToolApproval
    {
        $approval = (new AiToolApproval())
            ->setToolName($toolName)
            ->setModule('commerceagents')
            ->setAclResource('admin.product')
            ->setAclAccess('update')
            ->setTarget($target)
            ->setSummary('Proposal on '.$target)
            ->setOriginalArguments('{}')
            ->setArguments('{}')
            ->setBeforeState(json_encode($before, \JSON_THROW_ON_ERROR))
            ->setAfterState(json_encode($after, \JSON_THROW_ON_ERROR))
            ->setStatus($status)
            ->setChannel('gateway')
            ->setCorrelationId($correlationId)
            ->setProposedByType('system')
            ->setProposedByHash(str_repeat('a', 64))
            ->setExpiresAt(new \DateTime('+1 day'));
        $approval->save();

        return $approval;
    }
}
