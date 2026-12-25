<?php

declare(strict_types=1);

namespace App\Database;

use RuntimeException;

final class Migrator
{
    private Database $db;
    private string $migrationsDir;

    public function __construct(Database $db, string $migrationsDir)
    {
        $this->db = $db;
        $this->migrationsDir = rtrim($migrationsDir, DIRECTORY_SEPARATOR);
    }

    /**
     * @return array{applied: string[], skipped: string[]}
     */
    public function migrate(): array
    {
        $pdo = $this->db->pdo();
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `migrations` (
                `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                `name` VARCHAR(150) NOT NULL,
                `batch` INT UNSIGNED NOT NULL DEFAULT 1,
                `applied_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uq_migrations_name` (`name`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $existing = $pdo->query("SELECT `name` FROM `migrations`")->fetchAll(\PDO::FETCH_COLUMN);
        $appliedSet = array_flip(is_array($existing) ? $existing : []);
        $maxBatch = (int) ($pdo->query("SELECT COALESCE(MAX(`batch`), 0) FROM `migrations`")->fetchColumn() ?: 0);
        $batch = $maxBatch + 1;

        $files = glob($this->migrationsDir . DIRECTORY_SEPARATOR . '*.php') ?: [];
        sort($files, SORT_NATURAL);

        $applied = [];
        $skipped = [];

        foreach ($files as $file) {
            $migration = require $file;
            if (!is_array($migration) || !isset($migration['name'], $migration['up']) || !is_callable($migration['up'])) {
                throw new RuntimeException('Invalid migration file: ' . basename($file));
            }
            $name = (string) $migration['name'];
            if (isset($appliedSet[$name])) {
                $skipped[] = $name;
                continue;
            }

            $up = $migration['up'];
            $up($pdo);

            $stmt = $pdo->prepare("INSERT INTO `migrations` (`name`, `batch`) VALUES (?, ?)");
            $stmt->execute([$name, $batch]);
            $applied[] = $name;
        }

        return ['applied' => $applied, 'skipped' => $skipped];
    }
}
