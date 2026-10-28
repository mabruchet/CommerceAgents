<?php

declare(strict_types=1);

namespace CommerceAgents\Tests\Config;

use PHPUnit\Framework\TestCase;

/**
 * The module no longer carries its own LLM layer: the AI layer of the core is the
 * only way to a model. Nothing may name a class of the former layer again.
 */
final class RemovedLlmLayerTest extends TestCase
{
    private const REMOVED = [
        'Agent\\Llm', 'LlmClientFactory', 'LlmClientInterface', 'LlmConfig', 'LlmEvent', 'ModelDiscovery',
        'ModelCatalog', 'ModelChoice', 'CostCalculator', 'BudgetGuard', 'BudgetStatus', 'ConnectionTester',
        'TokenUsageRepository', 'AgentSpendRepository', 'SetLlmApiKeyCommand', 'AgentModel',
    ];

    public function testNoSourceFileNamesAClassOfTheFormerLlmLayer(): void
    {
        $offenders = [];
        foreach (self::sourceFiles() as $path) {
            $content = (string) file_get_contents($path);
            foreach (self::REMOVED as $name) {
                if (str_contains($content, $name)) {
                    $offenders[] = substr($path, \strlen(self::root()) + 1).' names '.$name;
                }
            }
        }

        self::assertSame([], $offenders);
    }

    public function testTheRemovedDirectoriesAndFilesAreGone(): void
    {
        foreach (['Agent/Llm', 'Service/ModelCatalog.php', 'Service/BudgetGuard.php', 'Config/models.php', 'Command/SetLlmApiKeyCommand.php', 'Model/AgentModel.php'] as $path) {
            self::assertFileDoesNotExist(self::root().'/'.$path);
            self::assertDirectoryDoesNotExist(self::root().'/'.$path);
        }
    }

    private static function root(): string
    {
        return \dirname(__DIR__, 2);
    }

    /**
     * @return list<string>
     */
    private static function sourceFiles(): array
    {
        $files = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::root(), \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            $path = $file->getPathname();
            if (!$file->isFile() || 1 !== preg_match('/\.(php|twig|js|xml|sql)$/', $path)) {
                continue;
            }
            if (str_contains($path, '/Tests/') || str_contains($path, '/I18n/') || str_contains($path, '/Config/update/') || str_contains($path, '/vendor/')) {
                continue;
            }
            $files[] = $path;
        }
        sort($files);

        return $files;
    }
}
