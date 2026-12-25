<?php

declare(strict_types=1);

namespace App\Services;

use App\Database\Database;
use App\Telegram\BotApi;

/**
 * Reliable Broadcast Queue supporting all_users, selected_users, groups, and channels.
 * Handles text, photo, video, document, and forward broadcasts with rate pacing,
 * 429 retry_after handling, progress tracking, cancellation, and scheduled dispatch.
 */
final class BroadcastService
{
    private Database $db;
    private BotApi $api;
    private int $ratePerSec;

    public function __construct(Database $db, BotApi $api, int $ratePerSec = 24)
    {
        $this->db = $db;
        $this->api = $api;
        $this->ratePerSec = max(1, min(28, $ratePerSec));
    }

    /**
     * Create and populate recipient queue atomically.
     *
     * @param int[] $selectedUserIds
     */
    public function create(
        int $createdBy,
        string $targetType,
        string $contentType,
        ?string $textBody = null,
        ?string $mediaFileId = null,
        ?int $forwardFromChatId = null,
        ?int $forwardMessageId = null,
        array $selectedUserIds = [],
        ?string $scheduledAt = null
    ): int {
        return $this->db->transaction(function () use (
            $createdBy, $targetType, $contentType, $textBody, $mediaFileId,
            $forwardFromChatId, $forwardMessageId, $selectedUserIds, $scheduledAt
        ): int {
            $status = $scheduledAt !== null ? 'scheduled' : 'running';
            $this->db->execute("
                INSERT INTO `broadcasts`
                (`created_by`, `target_type`, `content_type`, `text_body`, `media_file_id`, `forward_from_chat_id`, `forward_message_id`, `selected_user_ids_json`, `status`, `scheduled_at`, `started_at`)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ", [
                $createdBy,
                $targetType,
                $contentType,
                $textBody,
                $mediaFileId,
                $forwardFromChatId,
                $forwardMessageId,
                $selectedUserIds !== [] ? json_encode($selectedUserIds) : null,
                $status,
                $scheduledAt,
                $scheduledAt === null ? gmdate('Y-m-d H:i:s') : null,
            ]);
            $broadcastId = (int) $this->db->pdo()->lastInsertId();

            $targets = $this->resolveTargets($targetType, $selectedUserIds);
            $stmt = $this->db->pdo()->prepare("INSERT IGNORE INTO `broadcast_recipients` (`broadcast_id`, `target_chat_id`, `status`) VALUES (?, ?, 'pending')");
            foreach ($targets as $chatId) {
                $stmt->execute([$broadcastId, $chatId]);
            }

            $total = count($targets);
            $this->db->execute("UPDATE `broadcasts` SET `total_count` = ? WHERE `id` = ?", [$total, $broadcastId]);
            return $broadcastId;
        });
    }

    public function cancel(int $broadcastId): bool
    {
        $affected = $this->db->execute(
            "UPDATE `broadcasts` SET `status` = 'cancelled', `cancelled_at` = UTC_TIMESTAMP() WHERE `id` = ? AND `status` IN ('draft','scheduled','running')",
            [$broadcastId]
        );
        $this->db->execute("UPDATE `broadcast_recipients` SET `status` = 'skipped' WHERE `broadcast_id` = ? AND `status` = 'pending'", [$broadcastId]);
        return $affected > 0;
    }

    /** @return array<string, mixed>|null */
    public function status(int $broadcastId): ?array
    {
        return $this->db->fetchOne("SELECT * FROM `broadcasts` WHERE `id` = ?", [$broadcastId]);
    }

    /** @return array<int, array<string, mixed>> */
    public function latest(int $limit = 10): array
    {
        return $this->db->fetchAll("SELECT * FROM `broadcasts` ORDER BY `id` DESC LIMIT ?", [$limit]);
    }

    /**
     * Worker batch processor: sends paced messages and respects 429 retry_after.
     */
    public function processBatch(int $batchSize = 25): int
    {
        // Promote due scheduled broadcasts to running
        $this->db->execute("
            UPDATE `broadcasts` SET `status` = 'running', `started_at` = UTC_TIMESTAMP()
            WHERE `status` = 'scheduled' AND `scheduled_at` <= UTC_TIMESTAMP()
        ");

        $active = $this->db->fetchOne("SELECT * FROM `broadcasts` WHERE `status` = 'running' ORDER BY `id` ASC LIMIT 1");
        if ($active === null) {
            return 0;
        }
        $broadcastId = (int) $active['id'];

        $recipients = $this->db->fetchAll("
            SELECT * FROM `broadcast_recipients`
            WHERE `broadcast_id` = ? AND `status` = 'pending'
              AND (`next_retry_at` IS NULL OR `next_retry_at` <= UTC_TIMESTAMP())
            ORDER BY `id` ASC
            LIMIT ?
        ", [$broadcastId, $batchSize]);

        if ($recipients === []) {
            $remaining = (int) $this->db->scalar(
                "SELECT COUNT(*) FROM `broadcast_recipients` WHERE `broadcast_id` = ? AND `status` = 'pending'",
                [$broadcastId]
            );
            if ($remaining === 0) {
                $this->db->execute("UPDATE `broadcasts` SET `status` = 'completed', `completed_at` = UTC_TIMESTAMP() WHERE `id` = ?", [$broadcastId]);
            }
            return 0;
        }

        $delayUs = (int) floor(1_000_000 / $this->ratePerSec);
        $processed = 0;

        foreach ($recipients as $rec) {
            $targetId = (int) $rec['target_chat_id'];
            $res = $this->deliver($active, $targetId);
            $processed++;

            if ($res['ok']) {
                $this->db->execute("UPDATE `broadcast_recipients` SET `status` = 'sent', `sent_at` = UTC_TIMESTAMP() WHERE `id` = ?", [$rec['id']]);
                $this->db->execute("UPDATE `broadcasts` SET `sent_count` = `sent_count` + 1 WHERE `id` = ?", [$broadcastId]);
            } elseif (!empty($res['retry_after'])) {
                $retryAt = gmdate('Y-m-d H:i:s', time() + max(1, (int) $res['retry_after']));
                $this->db->execute("UPDATE `broadcast_recipients` SET `attempts` = `attempts` + 1, `next_retry_at` = ?, `last_error` = ? WHERE `id` = ?", [$retryAt, '429 retry_after', $rec['id']]);
            } else {
                $this->db->execute("UPDATE `broadcast_recipients` SET `status` = 'failed', `attempts` = `attempts` + 1, `last_error` = ? WHERE `id` = ?", [mb_substr((string) ($res['description'] ?? 'failed'), 0, 255), $rec['id']]);
                $this->db->execute("UPDATE `broadcasts` SET `failed_count` = `failed_count` + 1 WHERE `id` = ?", [$broadcastId]);
                // Mark blocked private user inactive when Telegram confirms permanent 403
                if ((int) ($res['error_code'] ?? 0) === 403 && $targetId > 0) {
                    $this->db->execute("UPDATE `users` SET `is_active` = 0 WHERE `telegram_id` = ?", [$targetId]);
                }
            }

            usleep($delayUs);
        }

        return $processed;
    }

    /** @param array<string, mixed> $bc */
    private function deliver(array $bc, int $targetChatId): array
    {
        $type = (string) $bc['content_type'];
        $text = (string) ($bc['text_body'] ?? '');
        $media = (string) ($bc['media_file_id'] ?? '');

        return match ($type) {
            'photo' => $this->api->sendPhoto($targetChatId, $media, $text),
            'video' => $this->api->sendVideo($targetChatId, $media, $text),
            'document' => $this->api->sendDocument($targetChatId, $media, $text),
            'forward' => $this->api->forwardMessage($targetChatId, (int) $bc['forward_from_chat_id'], (int) $bc['forward_message_id']),
            default => $this->api->sendMessage($targetChatId, $text),
        };
    }

    /**
     * @param int[] $selectedUserIds
     * @return int[]
     */
    private function resolveTargets(string $targetType, array $selectedUserIds): array
    {
        return match ($targetType) {
            'selected_users' => array_values(array_unique(array_filter(array_map('intval', $selectedUserIds), static fn(int $id): bool => $id > 0))),
            'groups' => array_map('intval', array_column($this->db->fetchAll("SELECT `chat_id` FROM `groups` WHERE `chat_type` IN ('group','supergroup') AND `is_active` = 1"), 'chat_id')),
            'channels' => array_map('intval', array_column($this->db->fetchAll("SELECT `chat_id` FROM `groups` WHERE `chat_type` = 'channel' AND `is_active` = 1"), 'chat_id')),
            default => array_map('intval', array_column($this->db->fetchAll("SELECT `telegram_id` FROM `users` WHERE `has_started_private` = 1 AND `is_active` = 1 AND `is_banned` = 0"), 'telegram_id')),
        };
    }
}
