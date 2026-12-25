<?php

declare(strict_types=1);

namespace App\Services;

use App\Database\Database;

final class ConversationStateService
{
    private Database $db;

    public function __construct(Database $db)
    {
        $this->db = $db;
    }

    /** @param array<string, mixed> $payload */
    public function set(int $userId, int $chatId, string $state, array $payload = [], int $ttlSeconds = 600): void
    {
        $expiresAt = gmdate('Y-m-d H:i:s', time() + max(60, $ttlSeconds));
        $this->db->execute("
            INSERT INTO `conversation_states` (`user_id`, `chat_id`, `state`, `payload_json`, `expires_at`)
            VALUES (?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE
                `state` = VALUES(`state`),
                `payload_json` = VALUES(`payload_json`),
                `expires_at` = VALUES(`expires_at`)
        ", [$userId, $chatId, $state, json_encode($payload, JSON_UNESCAPED_UNICODE), $expiresAt]);
    }

    /** @return array{state: string, payload: array<string, mixed>}|null */
    public function get(int $userId, int $chatId): ?array
    {
        $row = $this->db->fetchOne(
            "SELECT `state`, `payload_json`, `expires_at` FROM `conversation_states` WHERE `user_id` = ? AND `chat_id` = ?",
            [$userId, $chatId]
        );
        if ($row === null) {
            return null;
        }
        if (strtotime((string) $row['expires_at'] . ' UTC') < time()) {
            $this->clear($userId, $chatId);
            return null;
        }
        $payload = json_decode((string) ($row['payload_json'] ?? '{}'), true);
        return [
            'state' => (string) $row['state'],
            'payload' => is_array($payload) ? $payload : [],
        ];
    }

    public function clear(int $userId, int $chatId): void
    {
        $this->db->execute(
            "DELETE FROM `conversation_states` WHERE `user_id` = ? AND `chat_id` = ?",
            [$userId, $chatId]
        );
    }

    public function cleanupExpired(): int
    {
        return $this->db->execute("DELETE FROM `conversation_states` WHERE `expires_at` < UTC_TIMESTAMP()");
    }
}
