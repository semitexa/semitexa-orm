<?php

declare(strict_types=1);

namespace Semitexa\Orm\Domain\Model;

class ExecutionPlan
{
    /** @var DdlOperation[] */
    private array $operations = [];

    /** @var list<string> */
    private array $left = [];

    public function addOperation(DdlOperation $operation): void
    {
        $this->operations[] = $operation;
    }

    /**
     * @return DdlOperation[]
     */
    public function getOperations(): array
    {
        return $this->operations;
    }

    /** Names what the code no longer has and the plan does not take out of the database, for whoever reads the plan. */
    public function leave(string $what): void
    {
        $this->left[] = $what;
    }

    /** @return list<string> */
    public function getLeft(): array
    {
        return $this->left;
    }

    /**
     * @return DdlOperation[]
     */
    public function getSafeOperations(): array
    {
        return array_values(array_filter(
            $this->operations,
            fn(DdlOperation $op) => !$op->isDestructive,
        ));
    }

    /**
     * @return DdlOperation[]
     */
    public function getDestructiveOperations(): array
    {
        return array_values(array_filter(
            $this->operations,
            fn(DdlOperation $op) => $op->isDestructive,
        ));
    }

    /**
     * What the sync refuses, before it does anything: the changes this database cannot make in an existing table, among
     * those the sync would run.
     *
     * @return list<DdlOperation>
     */
    public function getRefusedOperations(bool $allowDestructive = false): array
    {
        return array_values(array_filter(
            $this->operations,
            static fn (DdlOperation $op): bool => $op->isRefused() && ($allowDestructive || !$op->isDestructive),
        ));
    }

    public function isEmpty(): bool
    {
        return $this->operations === [];
    }

    public function hasDestructiveOperations(): bool
    {
        return $this->getDestructiveOperations() !== [];
    }

    /**
     * @return string[]
     */
    public function toSqlStatements(bool $includeDestructive = false): array
    {
        $statements = [];

        foreach ($this->operations as $op) {
            if ($op->isDestructive && !$includeDestructive) {
                continue;
            }
            $statements[] = $op->sql;
        }

        return $statements;
    }

    /** @param bool $allowDestructive whether the sync runs the destructive ones too: only then can one of them be refused */
    public function getSummary(bool $allowDestructive = false): string
    {
        $refusedOnes = $this->getRefusedOperations($allowDestructive);
        $canRun = static fn (DdlOperation $op): bool => !in_array($op, $refusedOnes, true);
        $refused = count($refusedOnes);
        $safe = count(array_filter($this->getSafeOperations(), $canRun));
        $destructive = count(array_filter($this->getDestructiveOperations(), $canRun));
        $lines = [];

        if ($safe > 0) {
            $lines[] = "Safe operations: {$safe}";
        }
        if ($refused > 0) {
            $lines[] = "Refused operations: {$refused} (SQLite cannot make them in an existing table, and the sync does nothing while the plan holds one)";
        }
        if ($destructive > 0) {
            $lines[] = "Destructive operations: {$destructive} (require --allow-destructive)";
        }
        if ($lines === []) {
            $lines[] = 'No changes needed.';
        }
        foreach ($this->left as $what) {
            $lines[] = "Not in the code any more, left in the database: {$what}";
        }

        return implode("\n", $lines);
    }
}
