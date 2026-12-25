<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Database\Database;

/**
 * Atomic Telegram update deduplication using processed_updates.update_id PRIMARY KEY.
 */
final class UpdateDedupMiddleware
{
    private Database $db;

    public function __construct(Database $db)
    {
        $this->db = $db;
    }

    public function acquire(int $updateId, ?int $chatId, string $updateType): bool
    {
        if ($updateId <= 0) {
            return true;
        }
        $affected = $this->db->execute(
            "INSERT IGNORE INTO `processed_updates` (`update_id`, `chat_id`, `update_type`, `processed_at`) VALUES (?, ?, ?, UTC_TIMESTAMP())",
            [$updateId, $chatId, $updateType]
        );
        return $affected === 1;
    }

    public function cleanupOlderThanDays(int $days = 7): int
    {
        return $this->db->execute(
            "DELETE FROM `processed_updates` WHERE `processed_at` < DATE_SUB(UTC_TIMESTAMP(), INTERVAL ? DAY)",
            [max(1, $days)]
        );
    }
}
