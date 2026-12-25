<?php

declare(strict_types=1);

namespace App\Logging;

use App\Core\SecretMasker;
use App\Database\Database;
use App\Telegram\BotApi;

final class AuditLogger
{
    private Database $db;
    private BotApi $api;

    public function __construct(Database $db, BotApi $api)
    {
        $this->db = $db;
        $this->api = $api;
    }

    /** @param array<string, mixed> $details */
    public function record(?int $actorUserId, ?int $chatId, string $eventType, string $outcome = 'ok', array $details = []): void
    {
        $safeDetails = SecretMasker::maskContext($details);
        $this->db->execute("
            INSERT INTO `audit_logs` (`actor_user_id`, `chat_id`, `event_type`, `outcome`, `details_json`)
            VALUES (?, ?, ?, ?, ?)
        ", [
            $actorUserId,
            $chatId,
            mb_substr($eventType, 0, 80),
            mb_substr($outcome, 0, 32),
            json_encode($safeDetails, JSON_UNESCAPED_UNICODE),
        ]);

        // Optionally mirror to group log channel (never relies on channel delivery as primary record)
        if ($chatId !== null && $chatId < 0) {
            $group = $this->db->fetchOne("
                SELECT g.`log_channel_id`, gs.`log_to_channel`
                FROM `groups` g
                LEFT JOIN `group_settings` gs ON gs.`chat_id` = g.`chat_id`
                WHERE g.`chat_id` = ?
            ", [$chatId]);
            if ($group !== null && !empty($group['log_to_channel']) && !empty($group['log_channel_id'])) {
                $summary = sprintf(
                    "📋 <b>%s</b>\nChat: <code>%d</code>\nActor: <code>%s</code>\nOutcome: <code>%s</code>",
                    htmlspecialchars($eventType, ENT_QUOTES, 'UTF-8'),
                    $chatId,
                    $actorUserId !== null ? (string) $actorUserId : 'system',
                    htmlspecialchars($outcome, ENT_QUOTES, 'UTF-8')
                );
                $this->api->sendMessage((int) $group['log_channel_id'], $summary);
            }
        }
    }

    /** @return array<int, array<string, mixed>> */
    public function latest(int $limit = 20, ?int $chatId = null): array
    {
        if ($chatId !== null) {
            return $this->db->fetchAll(
                "SELECT * FROM `audit_logs` WHERE `chat_id` = ? ORDER BY `id` DESC LIMIT ?",
                [$chatId, $limit]
            );
        }
        return $this->db->fetchAll("SELECT * FROM `audit_logs` ORDER BY `id` DESC LIMIT ?", [$limit]);
    }
}
