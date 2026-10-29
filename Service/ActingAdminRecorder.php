<?php

declare(strict_types=1);

namespace CommerceAgents\Service;

use CommerceAgents\Model\AgentChannelQuery;
use CommerceAgents\Model\AgentDefinition;
use CommerceAgents\Model\AgentDefinitionQuery;
use Thelia\Core\Security\SecurityContext;
use Thelia\Model\Admin;

/**
 * Whoever changes what an agent does, or where its output goes, becomes the administrator it acts for: its
 * scheduled and triggered runs are then offered his tools, never more. This never raises a right: an
 * administrator who edits an agent of a superadministrator narrows it to his own rights.
 *
 * Nobody logged in (a command, the demo seed) leaves the column as it is.
 */
final readonly class ActingAdminRecorder
{
    public function __construct(
        private SecurityContext $securityContext,
    ) {
    }

    /**
     * Sets the logged-in administrator on the definition; the caller saves it.
     */
    public function record(AgentDefinition $definition): void
    {
        $adminId = $this->currentAdminId();
        if ($adminId !== null) {
            $definition->setActingAdminId($adminId);
        }
    }

    public function recordOn(int $agentDefinitionId): void
    {
        $adminId = $this->currentAdminId();
        if ($adminId === null) {
            return;
        }

        $definition = AgentDefinitionQuery::create()->findPk($agentDefinitionId);
        if ($definition !== null && $definition->getActingAdminId() !== $adminId) {
            $definition->setActingAdminId($adminId)->save();
        }
    }

    /**
     * A connector's settings (a webhook URL, a recipient) decide where the output of every agent using it goes.
     */
    public function recordOnAgentsSendingTo(string $connectorCode): void
    {
        if ($this->currentAdminId() === null) {
            return;
        }

        $agentDefinitionIds = AgentChannelQuery::create()
            ->filterByConnectorCode($connectorCode)
            ->select(['AgentDefinitionId'])
            ->distinct()
            ->find()
            ->getData();

        foreach ($agentDefinitionIds as $agentDefinitionId) {
            $this->recordOn((int) $agentDefinitionId);
        }
    }

    private function currentAdminId(): ?int
    {
        $admin = $this->securityContext->getAdminUser();

        return $admin instanceof Admin ? $admin->getId() : null;
    }
}
