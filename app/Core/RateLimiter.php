<?php

declare(strict_types=1);

namespace App\Core;

use App\Database\Database;

final class RateLimiter
{
    private Database $db;

    public function __construct(Database $db)
    {
        $this->db = $db;
    }

    public function allow(string $key, int $maxHits, int $windowSeconds): bool
    {
        $now = time();
        $windowStart = $now - ($now % max(1, $windowSeconds));
        $expiresAt = $windowStart + $windowSeconds + 10;
        $hashedKey = 'rl:' . hash('sha256', $key) . ':' . $windowStart;

        $pdo = $this->db->pdo();
        $stmt = $pdo->prepare("
            INSERT INTO `rate_limits` (`rate_key`, `hits`, `window_start`, `expires_at`)
            VALUES (?, 1, ?, ?)
            ON DUPLICATE KEY UPDATE `hits` = `hits` + 1
        ");
        $stmt->execute([$hashedKey, $windowStart, $expiresAt]);

        $check = $pdo->prepare("SELECT `hits` FROM `rate_limits` WHERE `rate_key` = ?");
        $check->execute([$hashedKey]);
        $hits = (int) $check->fetchColumn();

        return $hits <= $maxHits;
    }

    public function cleanupExpired(): int
    {
        $stmt = $this->db->pdo()->prepare("DELETE FROM `rate_limits` WHERE `expires_at` < ?");
        $stmt->execute([time()]);
        return $stmt->rowCount();
    }
}
