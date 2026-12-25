<?php

declare(strict_types=1);

namespace App\Security;

use App\Database\Database;

/**
 * Short server-side callback token store (fits Telegram 64-byte callback_data limit).
 * Prevents forged payloads, cross-user callback hijacking, and replay attacks.
 */
final class CallbackGuard
{
    private Database $db;

    public function __construct(Database $db)
    {
        $this->db = $db;
    }

    /** @param array<string, mixed> $payload */
    public function issue(int $actorUserId, ?int $chatId, string $action, array $payload = [], int $ttlSeconds = 900, bool $singleUse = true): string
    {
        $token = bin2hex(random_bytes(8)); // 16 ASCII hex chars
        $expiresAt = gmdate('Y-m-d H:i:s', time() + max(30, $ttlSeconds));

        $this->db->execute("
            INSERT INTO `callback_tokens` (`token`, `actor_user_id`, `chat_id`, `action`, `payload_json`, `is_single_use`, `expires_at`)
            VALUES (?, ?, ?, ?, ?, ?, ?)
        ", [
            $token,
            $actorUserId,
            $chatId,
            $action,
            json_encode($payload, JSON_UNESCAPED_UNICODE),
            $singleUse ? 1 : 0,
            $expiresAt,
        ]);

        return $token;
    }

    /**
     * Atomically validate and (if single-use) consume a callback token bound to actor_user_id.
     *
     * @return array{action: string, chat_id: int|null, payload: array<string, mixed>}|null
     */
    public function consume(string $token, int $actorUserId): ?array
    {
        if (!preg_match('/^[a-f0-9]{16}$/', $token)) {
            return null;
        }

        return $this->db->transaction(function () use ($token, $actorUserId): ?array {
            $row = $this->db->fetchOne(
                "SELECT * FROM `callback_tokens` WHERE `token` = ? FOR UPDATE",
                [$token]
            );
            if ($row === null) {
                return null;
            }
            if ((int) $row['actor_user_id'] !== $actorUserId) {
                return null;
            }
            if (strtotime((string) $row['expires_at'] . ' UTC') < time()) {
                return null;
            }
            if ((int) $row['is_single_use'] === 1 && $row['used_at'] !== null) {
                return null;
            }
            if ((int) $row['is_single_use'] === 1) {
                $this->db->execute(
                    "UPDATE `callback_tokens` SET `used_at` = UTC_TIMESTAMP() WHERE `token` = ?",
                    [$token]
                );
            }
            $payload = json_decode((string) ($row['payload_json'] ?? '{}'), true);
            return [
                'action' => (string) $row['action'],
                'chat_id' => $row['chat_id'] !== null ? (int) $row['chat_id'] : null,
                'payload' => is_array($payload) ? $payload : [],
            ];
        });
    }

    public function cleanupExpired(): int
    {
        return $this->db->execute("DELETE FROM `callback_tokens` WHERE `expires_at` < DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 DAY)");
    }
}
