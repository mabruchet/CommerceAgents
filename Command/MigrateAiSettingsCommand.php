<?php

declare(strict_types=1);

namespace CommerceAgents\Command;

use CommerceAgents\Service\Migration\LegacyAiSettingsMigrator;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'commerceagents:migrate-ai-settings',
    description: 'Moves the LLM keys and budgets of the module to the AI settings of the core, then deletes the old ones',
)]
final class MigrateAiSettingsCommand extends Command
{
    public function __construct(private readonly LegacyAiSettingsMigrator $migrator)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Say what would be moved without writing anything');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $report = $this->migrator->migrate((bool) $input->getOption('dry-run'));

        $io->listing($report->lines());

        return $report->hasFailed() ? Command::FAILURE : Command::SUCCESS;
    }
}
