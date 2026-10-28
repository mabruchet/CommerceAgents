<?php

declare(strict_types=1);

namespace CommerceAgents\Service\Migration;

/**
 * What a run of the migration did, line by line. A line never holds a secret.
 */
final class LegacyAiMigrationReport
{
    /** @var list<string> */
    private array $lines = [];

    private int $changes = 0;

    private bool $failed = false;

    public function done(string $line): void
    {
        $this->lines[] = $line;
        ++$this->changes;
    }

    public function note(string $line): void
    {
        $this->lines[] = $line;
    }

    public function fail(string $line): void
    {
        $this->lines[] = $line;
        $this->failed = true;
    }

    /**
     * @return list<string>
     */
    public function lines(): array
    {
        return $this->lines;
    }

    public function changes(): int
    {
        return $this->changes;
    }

    public function hasFailed(): bool
    {
        return $this->failed;
    }
}
