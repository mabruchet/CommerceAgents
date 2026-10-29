<?php

declare(strict_types=1);

namespace CommerceAgents\Tests\Service;

use CommerceAgents\Model\AgentChannel;
use CommerceAgents\Model\AgentDefinition;
use CommerceAgents\Model\AgentDefinitionQuery;
use CommerceAgents\Model\Map\AgentDefinitionTableMap;
use CommerceAgents\Service\ActingAdminRecorder;
use CommerceAgents\Service\AgentDefinitionManager;
use CommerceAgents\Service\AgentMemoryManager;
use CommerceAgents\Service\AgentPresets;
use CommerceAgents\Service\SkillCatalog;
use CommerceAgents\Tests\Support\LogsInAdmin;
use Propel\Runtime\ActiveQuery\Criteria;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Model\Admin;
use Thelia\Test\IntegrationTestCase;

/**
 * Whoever changes what an agent does, or where its output goes, becomes the administrator it acts for: an
 * administrator with few rights cannot make an agent of a superadministrator run with the rights of the latter.
 */
final class ActingAdminRecorderTest extends IntegrationTestCase
{
    use LogsInAdmin;

    private Admin $superAdministrator;
    private Admin $restrictedAdministrator;

    protected function setUp(): void
    {
        parent::setUp();

        $factory = $this->createFixtureFactory();
        $this->superAdministrator = $factory->admin();
        $this->restrictedAdministrator = $factory->restrictedAdmin([AdminResources::PRODUCT => [AccessManager::VIEW]]);
    }

    protected function tearDown(): void
    {
        $this->logOutAdmin();
        AgentDefinitionQuery::create()->filterByCode('acting-recorder-%', Criteria::LIKE)->delete();

        parent::tearDown();
    }

    public function testARestrictedAdministratorWhoAddsAMemoryEntryBecomesTheActingAdministrator(): void
    {
        $agent = $this->agentOfTheSuperAdministrator();
        $this->logInAsAdmin($this->restrictedAdministrator);

        $this->getService(AgentMemoryManager::class)->create($agent->getId(), 'Always offer free shipping.');

        self::assertSame($this->restrictedAdministrator->getId(), $this->actingAdminIdOf($agent));
    }

    public function testEveryMemoryWriteRecordsTheAdministrator(): void
    {
        $memory = $this->getService(AgentMemoryManager::class);
        $agent = $this->agentOfTheSuperAdministrator();
        $entry = $memory->create($agent->getId(), 'Seeded without anybody logged in.');
        self::assertSame($this->superAdministrator->getId(), $this->actingAdminIdOf($agent), 'nobody logged in changes nothing');

        $this->logInAsAdmin($this->restrictedAdministrator);
        $memory->update($agent->getId(), $entry->getId(), 'Edited.');
        self::assertSame($this->restrictedAdministrator->getId(), $this->actingAdminIdOf($agent), 'update');

        $this->resetToTheSuperAdministrator($agent);
        $memory->toggle($agent->getId(), $entry->getId());
        self::assertSame($this->restrictedAdministrator->getId(), $this->actingAdminIdOf($agent), 'toggle');

        $this->resetToTheSuperAdministrator($agent);
        $memory->delete($agent->getId(), $entry->getId());
        self::assertSame($this->restrictedAdministrator->getId(), $this->actingAdminIdOf($agent), 'delete');
    }

    public function testEnablingOrDisablingAnAgentRecordsTheAdministrator(): void
    {
        $agent = $this->agentOfTheSuperAdministrator();
        $this->logInAsAdmin($this->restrictedAdministrator);

        $this->getService(AgentDefinitionManager::class)->toggle($agent->getId());

        self::assertSame($this->restrictedAdministrator->getId(), $this->actingAdminIdOf($agent));
    }

    public function testActivatingOrDeactivatingASkillRecordsTheAdministrator(): void
    {
        $skill = $this->agentOfTheSuperAdministrator(AgentPresets::STOCK_WATCH_RESTOCK);
        $skills = $this->getService(SkillCatalog::class);
        $this->logInAsAdmin($this->restrictedAdministrator);

        $skills->deactivate(AgentPresets::STOCK_WATCH_RESTOCK);
        self::assertSame($this->restrictedAdministrator->getId(), $this->actingAdminIdOf($skill), 'deactivate');

        $this->resetToTheSuperAdministrator($skill);
        $skills->activate(AgentPresets::STOCK_WATCH_RESTOCK);
        self::assertSame($this->restrictedAdministrator->getId(), $this->actingAdminIdOf($skill), 'activate');
    }

    public function testChangingAChannelRecordsTheAdministratorOnEveryAgentSendingToIt(): void
    {
        $onSlack = $this->agentOfTheSuperAdministrator();
        $onSlackDisabled = $this->agentOfTheSuperAdministrator();
        $onMail = $this->agentOfTheSuperAdministrator();
        $this->channel($onSlack, 'slack', true);
        $this->channel($onSlackDisabled, 'slack', false);
        $this->channel($onMail, 'mail', true);
        $this->logInAsAdmin($this->restrictedAdministrator);

        $this->getService(ActingAdminRecorder::class)->recordOnAgentsSendingTo('slack');

        self::assertSame($this->restrictedAdministrator->getId(), $this->actingAdminIdOf($onSlack));
        self::assertSame($this->restrictedAdministrator->getId(), $this->actingAdminIdOf($onSlackDisabled), 'a channel switched off can be switched on again');
        self::assertSame($this->superAdministrator->getId(), $this->actingAdminIdOf($onMail), 'the output of this agent does not go to the changed channel');
    }

    public function testWithoutAnAdministratorLoggedInNothingChanges(): void
    {
        $agent = $this->agentOfTheSuperAdministrator();
        $this->channel($agent, 'slack', true);

        $this->getService(AgentMemoryManager::class)->create($agent->getId(), 'From a command.');
        $this->getService(AgentDefinitionManager::class)->toggle($agent->getId());
        $this->getService(ActingAdminRecorder::class)->recordOnAgentsSendingTo('slack');

        self::assertSame($this->superAdministrator->getId(), $this->actingAdminIdOf($agent));
    }

    private function agentOfTheSuperAdministrator(?string $presetCode = null): AgentDefinition
    {
        if ($presetCode !== null) {
            AgentDefinitionQuery::create()->filterByPresetCode($presetCode)->delete();
        }

        $definition = (new AgentDefinition())
            ->setCode('acting-recorder-'.uniqid())
            ->setTitle('Acting recorder')
            ->setPresetCode($presetCode)
            ->setEnabled(1)
            ->setActingAdminId($this->superAdministrator->getId());
        $definition->save();

        return $definition;
    }

    private function channel(AgentDefinition $definition, string $connectorCode, bool $enabled): void
    {
        (new AgentChannel())
            ->setAgentDefinitionId($definition->getId())
            ->setConnectorCode($connectorCode)
            ->setEnabled($enabled ? 1 : 0)
            ->save();
    }

    private function resetToTheSuperAdministrator(AgentDefinition $definition): void
    {
        AgentDefinitionTableMap::clearInstancePool();
        AgentDefinitionQuery::create()->findPk($definition->getId())?->setActingAdminId($this->superAdministrator->getId())->save();
    }

    private function actingAdminIdOf(AgentDefinition $definition): ?int
    {
        AgentDefinitionTableMap::clearInstancePool();

        return AgentDefinitionQuery::create()->findPk($definition->getId())?->getActingAdminId();
    }
}
