<?php

declare(strict_types=1);

namespace CommerceAgents\Service\Migration;

use CommerceAgents\Agent\AgentRuntime;
use CommerceAgents\CommerceAgents;
use CommerceAgents\Model\AgentDefinitionQuery;
use CommerceAgents\Service\Channel\ChannelSettingsEncryptor;
use Propel\Runtime\ActiveQuery\Criteria;
use Thelia\Domain\Ai\AiJurisdiction;
use Thelia\Domain\Ai\AiProvider;
use Thelia\Domain\Ai\Exception\AiExceptionInterface;
use Thelia\Domain\Ai\Provider\AiBaseUrlValidator;
use Thelia\Domain\Ai\Vault\AiKeyVault;
use Thelia\Model\AiConnection;
use Thelia\Model\AiConnectionQuery;
use Thelia\Model\AiUsageSetting;
use Thelia\Model\AiUsageSettingQuery;
use Thelia\Model\ModuleConfigQuery;

/**
 * Moves what the module kept for its own LLM layer to the AI layer of the core: each provider key becomes a
 * connection (the key goes through the vault of the core), the monthly budgets become the budget of a usage,
 * and the old rows are deleted so that no secret stays in two places.
 *
 * Replayed, it finds nothing and changes nothing. A provider whose key cannot be moved is left untouched and
 * reported, never half deleted. The model chosen per provider or per agent and the daily message limit have no
 * counterpart in the core and are dropped: the range of the usage decides the model, the core limits the rate.
 */
final readonly class LegacyAiSettingsMigrator
{
    /** Provider of the module (as stored) => provider of the core. */
    private const PROVIDERS = [
        'anthropic' => AiProvider::Anthropic,
        'mistral' => AiProvider::Mistral,
        'openai_compatible' => AiProvider::OpenAiCompatible,
    ];

    private const BARE_KEYS = ['api_key', 'base_url', 'model', 'provider'];

    private const BUDGET_KEYS = ['monthly_budget_usd', 'budget_warning_percent', 'budget_block', 'daily_message_limit'];

    public function __construct(
        private ChannelSettingsEncryptor $encryptor,
        private AiKeyVault $vault,
        private AiBaseUrlValidator $baseUrlValidator,
    ) {
    }

    public function hasLegacySettings(): bool
    {
        return [] !== $this->legacyRows() || [] !== $this->agentBudgets();
    }

    public function migrate(bool $dryRun = false): LegacyAiMigrationReport
    {
        $report = new LegacyAiMigrationReport();
        $rows = $this->legacyRows();
        $agentBudgets = $this->agentBudgets();

        if ([] === $rows && [] === $agentBudgets) {
            $report->note('Nothing to migrate: no setting of the former LLM layer is left.');

            return $report;
        }

        $prefix = $dryRun ? '[dry-run] ' : '';
        $allMoved = true;

        foreach (self::PROVIDERS as $legacyName => $provider) {
            $allMoved = $this->migrateProvider($legacyName, $provider, $rows, $dryRun, $prefix, $report) && $allMoved;
        }

        $obsolete = array_values(array_filter(
            array_keys($rows),
            static fn (string $name): bool => str_starts_with($name, 'model_') || \in_array($name, ['model', 'budget_warning_percent', 'budget_block', 'daily_message_limit'], true),
        ));
        if ([] !== $obsolete) {
            $report->note(\sprintf('Dropped without a counterpart in the core (the range of each usage picks the model, the core limits the rate): %s.', implode(', ', $obsolete)));
        }

        $allMoved = $this->migrateBudgets($rows, $agentBudgets, $dryRun, $prefix, $report) && $allMoved;
        $this->noteUsagesWithoutBudget($rows, $report);

        if (!$dryRun && $allMoved) {
            foreach ([...self::BARE_KEYS, ...self::BUDGET_KEYS] as $name) {
                $this->delete($name);
            }
        }

        $report->note($allMoved
            ? 'Next step: in the AI settings of the back office, give the "fast" and "standard" ranges a model of the new connection.'
            : 'Some settings could not be moved: they are kept. Fix the cause above, then run the command again.');

        return $report;
    }

    /**
     * @param array<string, string> $rows
     */
    private function migrateProvider(string $legacyName, AiProvider $provider, array $rows, bool $dryRun, string $prefix, LegacyAiMigrationReport $report): bool
    {
        $rawKey = $rows['api_key_'.$legacyName] ?? '';
        $baseUrl = trim($rows['base_url_'.$legacyName] ?? '');

        // Settings of module 0.1.x: one provider, bare names; it is the stored provider, Anthropic otherwise.
        $bareProvider = str_replace('-', '_', $rows['provider'] ?? 'anthropic');
        if ('' === $rawKey && ($bareProvider === $legacyName || !isset(self::PROVIDERS[$bareProvider]) && 'anthropic' === $legacyName)) {
            $rawKey = $rows['api_key'] ?? '';
            $baseUrl = '' !== $baseUrl ? $baseUrl : trim($rows['base_url'] ?? '');
        }

        if ('' === $rawKey) {
            $this->deleteProviderRows($legacyName, $dryRun);

            return true;
        }

        $code = 'commerceagents-'.str_replace('_', '-', $legacyName);
        $connection = AiConnectionQuery::create()->findOneByCode($code);

        if (null !== $connection) {
            $report->done(\sprintf('%sThe connection "%s" already exists: the old %s key is deleted.', $prefix, $code, $legacyName));
            $this->deleteProviderRows($legacyName, $dryRun);

            return true;
        }

        $plainKey = $this->readKey($rawKey);
        if (null === $plainKey) {
            $report->fail(\sprintf('The %s key could not be decrypted (was the application secret changed?): it is left in place. Enter it again in the AI settings of the core.', $legacyName));

            return false;
        }

        if ('' !== $baseUrl) {
            try {
                $this->baseUrlValidator->validate($baseUrl, false);
            } catch (AiExceptionInterface $refusal) {
                $report->fail(\sprintf('The %s address is refused by the core (%s): the key is left in place. Create the connection by hand in the AI settings.', $legacyName, $refusal->getMessage()));

                return false;
            }
        }

        if (!$dryRun) {
            $connection = new AiConnection();
            $connection
                ->setCode($code)
                ->setTitle(\sprintf('CommerceAgents (%s)', ucfirst(str_replace('_', ' ', $legacyName))))
                ->setProvider($provider->value)
                ->setJurisdiction(($provider->defaultJurisdiction('' === $baseUrl ? null : $baseUrl) ?? AiJurisdiction::OutsideEuropeanUnion)->value)
                ->setBaseUrl('' === $baseUrl ? null : $baseUrl)
                ->setApiKeyEncrypted($this->vault->encrypt($plainKey))
                ->setActive(1)
                ->save();
            $this->deleteProviderRows($legacyName, false);
        }

        $report->done(\sprintf('%sThe %s key moved to the connection "%s" of the core.', $prefix, $legacyName, $code));

        return true;
    }

    private function deleteProviderRows(string $legacyName, bool $dryRun): void
    {
        if ($dryRun) {
            return;
        }

        foreach (['api_key_', 'base_url_', 'model_'] as $prefix) {
            $this->delete($prefix.$legacyName);
        }
    }

    /**
     * @param array<string, string>      $rows
     * @param array<int, numeric-string> $agentBudgets
     */
    private function migrateBudgets(array $rows, array $agentBudgets, bool $dryRun, string $prefix, LegacyAiMigrationReport $report): bool
    {
        $moved = true;

        $global = (float) ($rows['monthly_budget_usd'] ?? 0);
        if ($global > 0) {
            $moved = $this->carryBudget(AgentRuntime::SHOPPING_USAGE, $global, 'monthly budget', $dryRun, $prefix, $report) && $moved;
        }

        $perAgent = array_sum(array_map('floatval', $agentBudgets));
        if ($perAgent > 0) {
            $moved = $this->carryBudget(AgentRuntime::RUN_USAGE, $perAgent, 'sum of the budgets of the agents', $dryRun, $prefix, $report) && $moved;
        }

        if ($moved && !$dryRun && [] !== $agentBudgets) {
            foreach (AgentDefinitionQuery::create()->filterByMonthlyBudgetUsd(null, Criteria::ISNOTNULL)->find() as $definition) {
                $definition->setMonthlyBudgetUsd(null)->save();
            }
        }

        return $moved;
    }

    /**
     * The former layer had one budget, 0 meaning unlimited; the core has one per usage, and a public usage without
     * a budget is inactive. The merchant reads here what the migration leaves without a cap or without a chat.
     *
     * @param array<string, string> $rows
     */
    private function noteUsagesWithoutBudget(array $rows, LegacyAiMigrationReport $report): void
    {
        $report->note(\sprintf('The usage %s gets no budget from this migration: its spending is not capped until you give it one in the AI settings of the back office.', AgentRuntime::MERCHANT_USAGE));

        $shopping = AiUsageSettingQuery::create()->findOneByUsageId(AgentRuntime::SHOPPING_USAGE);
        $shoppingHasBudget = null !== $shopping && (float) $shopping->getMonthlyBudget() > 0;
        if ((float) ($rows['monthly_budget_usd'] ?? 0) <= 0 && !$shoppingHasBudget) {
            $report->note(\sprintf('The former monthly budget was 0, which meant unlimited: the usage %s has no budget, so the public chat stays inactive until you give it one in the AI settings of the back office.', AgentRuntime::SHOPPING_USAGE));
        }
    }

    private function carryBudget(string $usageId, float $amountUsd, string $label, bool $dryRun, string $prefix, LegacyAiMigrationReport $report): bool
    {
        $setting = AiUsageSettingQuery::create()->findOneByUsageId($usageId);

        if (null !== $setting && null !== $setting->getMonthlyBudget() && (float) $setting->getMonthlyBudget() > 0) {
            $report->note(\sprintf('The usage %s already has a budget in the core: the old %s (%.2f USD) is dropped.', $usageId, $label, $amountUsd));

            return true;
        }

        if (!$dryRun) {
            ($setting ?? (new AiUsageSetting())->setUsageId($usageId))
                ->setMonthlyBudget(number_format($amountUsd, 6, '.', ''))
                ->setCurrency('USD')
                ->save();
        }

        $report->done(\sprintf('%sThe %s (%.2f USD) is now the monthly budget of the usage %s.', $prefix, $label, $amountUsd, $usageId));

        return true;
    }

    private function readKey(string $stored): ?string
    {
        try {
            return $this->encryptor->decryptString($stored);
        } catch (\RuntimeException $failure) {
            // An old install may hold the key in the clear: decryption then fails on the shape, not on the key.
            return str_starts_with($failure->getMessage(), 'Corrupted') ? $stored : null;
        }
    }

    /**
     * @return array<string, string> name => value of the rows the former LLM layer wrote
     */
    private function legacyRows(): array
    {
        $rows = [];

        foreach (ModuleConfigQuery::create()->filterByModuleId(CommerceAgents::getModuleId())->find() as $config) {
            $name = $config->getName();
            if ($this->isLegacyName($name)) {
                $rows[$name] = (string) $config->getValue();
            }
        }

        return $rows;
    }

    /**
     * @return array<int, numeric-string>
     */
    private function agentBudgets(): array
    {
        $budgets = [];

        foreach (AgentDefinitionQuery::create()->filterByMonthlyBudgetUsd(null, Criteria::ISNOTNULL)->find() as $definition) {
            $budgets[$definition->getId()] = (string) $definition->getMonthlyBudgetUsd();
        }

        return $budgets;
    }

    private function isLegacyName(string $name): bool
    {
        return \in_array($name, [...self::BARE_KEYS, ...self::BUDGET_KEYS], true) || $this->isProviderRow($name);
    }

    private function isProviderRow(string $name): bool
    {
        return 1 === preg_match('/^(api_key|base_url|model)_(anthropic|mistral|openai_compatible)$/', $name);
    }

    private function delete(string $name): void
    {
        ModuleConfigQuery::create()
            ->filterByModuleId(CommerceAgents::getModuleId())
            ->filterByName($name)
            ->delete();
    }
}
