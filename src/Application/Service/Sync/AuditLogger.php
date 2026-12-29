<?php

declare(strict_types=1);

namespace Semitexa\Orm\Application\Service\Sync;

use Semitexa\Core\Log\FallbackErrorLogger;
use Semitexa\Orm\Domain\Model\DdlOperation;

class AuditLogger
{
    public function __construct(
        private readonly string $historyDir,
    ) {}

    /**
     * The database has these already. A history that cannot be written (a project mounted read-only, a full disk) is
     * said in PHP's error log with the SQL itself. That is STDERR for a command: a deploy has it in its output.
     *
     * @param list<DdlOperation> $operations
     */
    public function log(array $operations): void
    {
        if ($operations === []) {
            return;
        }

        $now = \DateTimeImmutable::createFromFormat('U.u', sprintf('%.6F', microtime(true)));
        $timestamp = $now !== false ? $now->format('Y-m-d_H-i-s.v') : date('Y-m-d_H-i-s') . '.' . substr((string) microtime(), 2, 3);

        $entries = [];
        foreach ($operations as $op) {
            $entries[] = [
                'type' => $op->type->value,
                'table' => $op->tableName,
                'destructive' => $op->isDestructive,
                'description' => $op->description,
                'sql' => $op->sql,
            ];
        }

        $data = [
            'timestamp' => date('c'),
            'operations_count' => count($operations),
            'operations' => $entries,
        ];

        $json = (string) json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);

        // Also write a .sql file for DevOps convenience
        $sqlLines = [
            '-- Semitexa ORM Sync — ' . date('c'),
            '-- Operations: ' . count($operations),
            '',
        ];

        foreach ($operations as $op) {
            $sqlLines[] = '-- ' . $op->description;
            $sqlLines[] = $op->sql . ';';
            $sqlLines[] = '';
        }

        $written = $this->write($timestamp . '_sync.json', $json);
        if ($this->write($timestamp . '_sync.sql', implode("\n", $sqlLines)) && $written) {
            return;
        }

        FallbackErrorLogger::log("The schema was changed, and its history could not be written to '{$this->historyDir}': let this user write there. The statements that were run:");
        foreach ($operations as $op) {
            FallbackErrorLogger::log($op->sql . ';');
        }
    }

    private function write(string $name, string $content): bool
    {
        return (is_dir($this->historyDir) || @mkdir($this->historyDir, 0755, true) || is_dir($this->historyDir))
            && @file_put_contents($this->historyDir . '/' . $name, $content) !== false;
    }
}
