<?php

declare(strict_types=1);

namespace App\Protection\AntiRaid;

use App\Database\Database;

/**
 * Rolling-baseline Anti-Raid protection.
 * Tightens gates temporarily on corroborated join spikes and auto-expires cleanly.
 */
final class AntiRaidProtection
{
    private Database $db;

    public function __construct(Database $db)
    {
        $this->db = $db;
    }

    /**
     * Record a join event and return true if emergency raid lockdown was triggered or is active.
     */
    public function recordAndCheckJoin(int $chatId, int $userId, ?string $inviteSource = null): bool
    {
        $settings = $this->db->fetchOne("SELECT * FROM `protection_settings` WHERE `chat_id` = ?", [$chatId]);
        if ($settings === null || empty($settings['antiraid_enabled'])) {
            return false;
        }

        $this->db->execute(
            "INSERT INTO `raid_events` (`chat_id`, `user_id`, `invite_source`) VALUES (?, ?, ?)",
            [$chatId, $userId, $inviteSource]
        );

        // Already in lockdown?
        if (!empty($settings['antiraid_lockdown_until']) && strtotime((string) $settings['antiraid_lockdown_until'] . ' UTC') > time()) {
            return true;
        }

        $window = max(10, (int) ($settings['antiraid_window_seconds'] ?? 30));
        $threshold = max(3, (int) ($settings['antiraid_join_threshold'] ?? 10));
        $multiplier = max(1.5, (float) ($settings['antiraid_baseline_multiplier'] ?? 3.0));
        $lockdownSeconds = max(60, (int) ($settings['antiraid_lockdown_seconds'] ?? 600));

        $recentJoins = (int) $this->db->scalar("
            SELECT COUNT(*) FROM `raid_events`
            WHERE `chat_id` = ? AND `joined_at` >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL ? SECOND)
        ", [$chatId, $window]);

        // Baseline: average joins per window over prior 10 minutes
        $priorCount = (int) $this->db->scalar("
            SELECT COUNT(*) FROM `raid_events`
            WHERE `chat_id` = ?
              AND `joined_at` < DATE_SUB(UTC_TIMESTAMP(), INTERVAL ? SECOND)
              AND `joined_at` >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 600 SECOND)
        ", [$chatId, $window]);
        $windowsInPrior = max(1.0, (600 - $window) / $window);
        $baselinePerWindow = max(1.0, $priorCount / $windowsInPrior);

        if ($recentJoins >= $threshold && $recentJoins >= ($baselinePerWindow * $multiplier)) {
            $until = gmdate('Y-m-d H:i:s', time() + $lockdownSeconds);
            $this->db->execute(
                "UPDATE `protection_settings` SET `antiraid_lockdown_until` = ? WHERE `chat_id` = ?",
                [$until, $chatId]
            );
            return true;
        }

        return false;
    }

    public function isInLockdown(int $chatId): bool
    {
        $row = $this->db->fetchOne(
            "SELECT `antiraid_enabled`, `antiraid_lockdown_until` FROM `protection_settings` WHERE `chat_id` = ?",
            [$chatId]
        );
        if ($row === null || empty($row['antiraid_enabled']) || empty($row['antiraid_lockdown_until'])) {
            return false;
        }
        return strtotime((string) $row['antiraid_lockdown_until'] . ' UTC') > time();
    }

    public function clearLockdown(int $chatId): void
    {
        $this->db->execute("UPDATE `protection_settings` SET `antiraid_lockdown_until` = NULL WHERE `chat_id` = ?", [$chatId]);
    }

    public function cleanupOld(): int
    {
        return $this->db->execute("DELETE FROM `raid_events` WHERE `joined_at` < DATE_SUB(UTC_TIMESTAMP(), INTERVAL 2 HOUR)");
    }
}
