<?php

declare(strict_types=1);

namespace CommerceAgents\Tests\Service\Migration;

use CommerceAgents\Agent\AgentRuntime;
use CommerceAgents\Command\MigrateAiSettingsCommand;
use CommerceAgents\CommerceAgents;
use CommerceAgents\Model\AgentDefinition;
use CommerceAgents\Model\AgentDefinitionQuery;
use CommerceAgents\Service\Channel\ChannelSettingsEncryptor;
use CommerceAgents\Service\Migration\LegacyAiSettingsMigrator;
use Symfony\Component\Console\Tester\CommandTester;
use Thelia\Domain\Ai\Vault\AiKeyVault;
use Thelia\Model\AiConnectionQuery;
use Thelia\Model\AiUsageSettingQuery;
use Thelia\Model\ModuleConfigQuery;
use Thelia\Test\IntegrationTestCase;

final class LegacyAiSettingsMigratorTest extends IntegrationTestCase
{
    private const PLAIN_KEY = 'sk-test-legacy-mistral-key';

    private const LEGACY_NAMES = [
        'api_key_mistral', 'base_url_mistral', 'model_mistral', 'api_key_anthropic', 'model_anthropic',
        'api_key_openai_compatible', 'api_key', 'base_url', 'model', 'provider',
        'monthly_budget_usd', 'budget_warning_percent', 'budget_block', 'daily_message_limit',
    ];

    private ChannelSettingsEncryptor $encryptor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->encryptor = self::getContainer()->get(ChannelSettingsEncryptor::class);
        $this->cleanUp();
    }

    protected function tearDown(): void
    {
        $this->cleanUp();
        parent::tearDown();
    }

    public function testMovesTheKeyToAConnectionAndCarriesTheBudgetThenDeletesTheOldRows(): void
    {
        CommerceAgents::setConfigValue('provider', 'mistral');
        CommerceAgents::setConfigValue('api_key_mistral', $this->encryptor->encryptString(self::PLAIN_KEY));
        CommerceAgents::setConfigValue('model_mistral', 'ministral-3b-latest');
        CommerceAgents::setConfigValue('monthly_budget_usd', '12.5000');
        CommerceAgents::setConfigValue('budget_block', '1');
        CommerceAgents::setConfigValue('daily_message_limit', '200');

        $report = $this->migrator()->migrate();

        self::assertFalse($report->hasFailed());
        self::assertGreaterThan(0, $report->changes());

        $connection = AiConnectionQuery::create()->findOneByCode('commerceagents-mistral');
        self::assertNotNull($connection);
        self::assertSame('mistral', $connection->getProvider());
        self::assertSame('eu', $connection->getJurisdiction());
        self::assertSame(self::PLAIN_KEY, self::getContainer()->get(AiKeyVault::class)->resolve($connection));
        self::assertStringNotContainsString(self::PLAIN_KEY, (string) $connection->getApiKeyEncrypted());

        $setting = AiUsageSettingQuery::create()->findOneByUsageId(AgentRuntime::SHOPPING_USAGE);
        self::assertNotNull($setting);
        self::assertSame(12.5, (float) $setting->getMonthlyBudget());
        self::assertSame('USD', $setting->getCurrency());

        foreach (self::LEGACY_NAMES as $name) {
            self::assertNull($this->storedRow($name), $name.' must be deleted');
        }
        self::assertStringNotContainsString(self::PLAIN_KEY, implode("\n", $report->lines()));
    }

    public function testASecondRunChangesNothingAndSaysSo(): void
    {
        CommerceAgents::setConfigValue('api_key_mistral', $this->encryptor->encryptString(self::PLAIN_KEY));
        CommerceAgents::setConfigValue('monthly_budget_usd', '5');

        $this->migrator()->migrate();
        $connections = AiConnectionQuery::create()->count();

        $replay = $this->migrator()->migrate();

        self::assertSame(0, $replay->changes());
        self::assertFalse($replay->hasFailed());
        self::assertStringContainsString('Nothing to migrate', $replay->lines()[0]);
        self::assertSame($connections, AiConnectionQuery::create()->count());
        self::assertFalse($this->migrator()->hasLegacySettings());
    }

    public function testAKeyStoredInTheClearByAnOldInstallIsMovedToo(): void
    {
        CommerceAgents::setConfigValue('api_key_anthropic', 'sk-ant-plain-test-key');

        $report = $this->migrator()->migrate();

        $connection = AiConnectionQuery::create()->findOneByCode('commerceagents-anthropic');
        self::assertFalse($report->hasFailed());
        self::assertNotNull($connection);
        self::assertSame('sk-ant-plain-test-key', self::getContainer()->get(AiKeyVault::class)->resolve($connection));
        self::assertSame('non_eu', $connection->getJurisdiction());
        self::assertNull($this->storedRow('api_key_anthropic'));
    }

    public function testAKeyThatCannotBeDecryptedIsKeptAndReported(): void
    {
        $foreign = (new ChannelSettingsEncryptor('another-application-secret'))->encryptString(self::PLAIN_KEY);
        CommerceAgents::setConfigValue('api_key_mistral', $foreign);
        CommerceAgents::setConfigValue('monthly_budget_usd', '9');

        $report = $this->migrator()->migrate();

        self::assertTrue($report->hasFailed());
        self::assertNull(AiConnectionQuery::create()->findOneByCode('commerceagents-mistral'));
        self::assertSame($foreign, $this->storedRow('api_key_mistral'));
        self::assertSame('9', $this->storedRow('monthly_budget_usd'), 'nothing is deleted while a key is left behind');
        self::assertStringNotContainsString($foreign, implode("\n", $report->lines()));
    }

    public function testDryRunWritesNothing(): void
    {
        $stored = $this->encryptor->encryptString(self::PLAIN_KEY);
        CommerceAgents::setConfigValue('api_key_mistral', $stored);

        $report = $this->migrator()->migrate(true);

        self::assertStringContainsString('[dry-run]', $report->lines()[0]);
        self::assertNull(AiConnectionQuery::create()->findOneByCode('commerceagents-mistral'));
        self::assertSame($stored, $this->storedRow('api_key_mistral'));
    }

    public function testAnExistingBudgetOfTheCoreIsNotOverwritten(): void
    {
        $setting = (new \Thelia\Model\AiUsageSetting())->setUsageId(AgentRuntime::SHOPPING_USAGE)->setMonthlyBudget('40.000000')->setCurrency('USD');
        $setting->save();
        CommerceAgents::setConfigValue('monthly_budget_usd', '3');

        $this->migrator()->migrate();

        $kept = AiUsageSettingQuery::create()->findOneByUsageId(AgentRuntime::SHOPPING_USAGE);
        self::assertSame(40.0, (float) $kept->getMonthlyBudget());
        self::assertNull($this->storedRow('monthly_budget_usd'));
    }

    public function testTheBudgetsOfTheAgentsAreSummedOntoTheRunsUsageAndCleared(): void
    {
        $first = (new AgentDefinition())->setCode('migration-test-a')->setTitle('A')->setEnabled(1)->setMonthlyBudgetUsd('4.0000');
        $first->save();
        $second = (new AgentDefinition())->setCode('migration-test-b')->setTitle('B')->setEnabled(1)->setMonthlyBudgetUsd('6.5000');
        $second->save();

        self::assertTrue($this->migrator()->hasLegacySettings());
        $this->migrator()->migrate();

        $setting = AiUsageSettingQuery::create()->findOneByUsageId(AgentRuntime::RUN_USAGE);
        self::assertNotNull($setting);
        self::assertSame(10.5, (float) $setting->getMonthlyBudget());
        self::assertNull(AgentDefinitionQuery::create()->findPk($first->getId())->getMonthlyBudgetUsd());
        self::assertFalse($this->migrator()->hasLegacySettings());

        $first->delete();
        $second->delete();
    }

    public function testTheReportSaysTheMerchantUsageHasNoBudget(): void
    {
        CommerceAgents::setConfigValue('monthly_budget_usd', '12.5');

        $lines = implode("\n", $this->migrator()->migrate()->lines());

        self::assertStringContainsString('The usage commerceagents.merchant_assistant gets no budget from this migration', $lines);
        self::assertStringNotContainsString('stays inactive', $lines, 'the public chat got the former budget');
    }

    public function testTheReportSaysAFormerUnlimitedBudgetLeavesThePublicChatInactive(): void
    {
        CommerceAgents::setConfigValue('monthly_budget_usd', '0');

        $lines = implode("\n", $this->migrator()->migrate()->lines());

        self::assertStringContainsString('The former monthly budget was 0, which meant unlimited: the usage commerceagents.shopping_assistant has no budget, so the public chat stays inactive', $lines);
    }

    public function testTheCommandRunsTheMigrationAndFailsWhenAKeyIsLeftBehind(): void
    {
        CommerceAgents::setConfigValue('api_key_mistral', $this->encryptor->encryptString(self::PLAIN_KEY));

        $tester = new CommandTester(new MigrateAiSettingsCommand($this->migrator()));
        self::assertSame(0, $tester->execute([]));
        self::assertStringContainsString('commerceagents-mistral', $tester->getDisplay());
        self::assertStringNotContainsString(self::PLAIN_KEY, $tester->getDisplay());

        CommerceAgents::setConfigValue('api_key_anthropic', (new ChannelSettingsEncryptor('another-application-secret'))->encryptString('x-key'));
        self::assertSame(1, $tester->execute([]));
    }

    private function migrator(): LegacyAiSettingsMigrator
    {
        return self::getContainer()->get(LegacyAiSettingsMigrator::class);
    }

    private function storedRow(string $name): ?string
    {
        return ModuleConfigQuery::create()
            ->filterByModuleId(CommerceAgents::getModuleId())
            ->filterByName($name)
            ->findOne()
            ?->getValue();
    }

    private function cleanUp(): void
    {
        foreach (self::LEGACY_NAMES as $name) {
            ModuleConfigQuery::create()->filterByModuleId(CommerceAgents::getModuleId())->filterByName($name)->delete();
        }
        AiConnectionQuery::create()->filterByCode('commerceagents-%', \Propel\Runtime\ActiveQuery\Criteria::LIKE)->delete();
        AiUsageSettingQuery::create()->filterByUsageId('commerceagents.%', \Propel\Runtime\ActiveQuery\Criteria::LIKE)->delete();
        AgentDefinitionQuery::create()->update(['MonthlyBudgetUsd' => null]);
    }
}
