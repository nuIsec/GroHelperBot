<?php

declare(strict_types=1);

namespace App\Moderation;

use App\Database\Database;
use App\Logging\AuditLogger;
use App\Telegram\BotApi;

/**
 * Single deterministic execution layer for all moderation actions.
 * Every duration expires relative to issuedAt (command timestamp), never worker execution time.
 * Tracks original_message_id and command_message_id independently.
 */
final class ModerationService
{
    private Database $db;
    private BotApi $api;
    private AuditLogger $audit;

    public function __construct(Database $db, BotApi $api, AuditLogger $audit)
    {
        $this->db = $db;
        $this->api = $api;
        $this->audit = $audit;
    }

    /**
     * @return array{ok: bool, action: string, error: string|null, warnings_count?: int, expires_at?: string|null}
     */
    public function execute(
        int $chatId,
        int $targetUserId,
        string $action,
        ?int $actorUserId = null,
        string $source = 'manual',
        string $ruleKey = '',
        string $reason = '',
        ?int $durationSeconds = null,
        ?int $issuedAtUnix = null,
        ?int $originalMessageId = null,
        ?int $commandMessageId = null
    ): array {
        $issuedUnix = $issuedAtUnix ?? time();
        $issuedAt = gmdate('Y-m-d H:i:s', $issuedUnix);
        $expiresUnix = ($durationSeconds !== null && $durationSeconds > 0) ? ($issuedUnix + $durationSeconds) : null;
        $expiresAt = $expiresUnix !== null ? gmdate('Y-m-d H:i:s', $expiresUnix) : null;

        $result = ['ok' => false, 'action' => $action, 'error' => null, 'expires_at' => $expiresAt];

        switch ($action) {
            case 'delete':
                if ($originalMessageId !== null) {
                    $res = $this->api->deleteMessage($chatId, $originalMessageId);
                    $result['ok'] = (bool) $res['ok'];
                    $result['error'] = $res['description'];
                }
                break;

            case 'warn':
                $this->db->execute("
                    INSERT INTO `user_warnings` (`chat_id`, `user_id`, `issued_by`, `source`, `reason`, `is_active`)
                    VALUES (?, ?, ?, ?, ?, 1)
                ", [$chatId, $targetUserId, $actorUserId, $source, mb_substr($reason, 0, 500)]);
                $count = (int) $this->db->scalar(
                    "SELECT COUNT(*) FROM `user_warnings` WHERE `chat_id` = ? AND `user_id` = ? AND `is_active` = 1",
                    [$chatId, $targetUserId]
                );
                $result['ok'] = true;
                $result['warnings_count'] = $count;
                break;

            case 'unwarn':
                $this->db->execute("
                    UPDATE `user_warnings` SET `is_active` = 0
                    WHERE `chat_id` = ? AND `user_id` = ? AND `is_active` = 1
                    ORDER BY `id` DESC LIMIT 1
                ", [$chatId, $targetUserId]);
                $result['ok'] = true;
                break;

            case 'mute':
                $tgUntil = ($expiresUnix !== null && $expiresUnix > time() + 30) ? $expiresUnix : 0;
                $res = $this->api->restrictChatMember($chatId, $targetUserId, BotApi::mutedPermissions(), $tgUntil);
                $result['ok'] = (bool) $res['ok'];
                $result['error'] = $res['description'];
                if ($result['ok']) {
                    $this->db->execute("UPDATE `user_mutes` SET `is_active` = 0 WHERE `chat_id` = ? AND `user_id` = ? AND `is_active` = 1", [$chatId, $targetUserId]);
                    $this->db->execute("
                        INSERT INTO `user_mutes` (`chat_id`, `user_id`, `issued_by`, `reason`, `issued_at`, `expires_at`, `is_active`)
                        VALUES (?, ?, ?, ?, ?, ?, 1)
                    ", [$chatId, $targetUserId, $actorUserId, mb_substr($reason, 0, 500), $issuedAt, $expiresAt]);
                }
                break;

            case 'unmute':
                $res = $this->api->restrictChatMember($chatId, $targetUserId, BotApi::defaultMemberPermissions(), 0);
                $result['ok'] = (bool) $res['ok'];
                $result['error'] = $res['description'];
                if ($result['ok']) {
                    $this->db->execute("UPDATE `user_mutes` SET `is_active` = 0 WHERE `chat_id` = ? AND `user_id` = ? AND `is_active` = 1", [$chatId, $targetUserId]);
                }
                break;

            case 'ban':
                $tgUntil = ($expiresUnix !== null && $expiresUnix > time() + 30) ? $expiresUnix : 0;
                $res = $this->api->banChatMember($chatId, $targetUserId, $tgUntil);
                $result['ok'] = (bool) $res['ok'];
                $result['error'] = $res['description'];
                if ($result['ok']) {
                    $this->db->execute("UPDATE `user_bans` SET `is_active` = 0 WHERE `chat_id` = ? AND `user_id` = ? AND `is_active` = 1", [$chatId, $targetUserId]);
                    $this->db->execute("
                        INSERT INTO `user_bans` (`chat_id`, `user_id`, `issued_by`, `reason`, `issued_at`, `expires_at`, `is_active`)
                        VALUES (?, ?, ?, ?, ?, ?, 1)
                    ", [$chatId, $targetUserId, $actorUserId, mb_substr($reason, 0, 500), $issuedAt, $expiresAt]);
                }
                break;

            case 'unban':
                $res = $this->api->unbanChatMember($chatId, $targetUserId, true);
                $result['ok'] = (bool) $res['ok'];
                $result['error'] = $res['description'];
                if ($result['ok']) {
                    $this->db->execute("UPDATE `user_bans` SET `is_active` = 0 WHERE `chat_id` = ? AND `user_id` = ? AND `is_active` = 1", [$chatId, $targetUserId]);
                }
                break;

            case 'kick':
                $res = $this->api->kickChatMember($chatId, $targetUserId);
                $result['ok'] = (bool) $res['ok'];
                $result['error'] = $res['description'];
                break;

            case 'restrict_links':
                $perms = BotApi::defaultMemberPermissions();
                $perms['can_add_web_page_previews'] = false;
                $res = $this->api->restrictChatMember($chatId, $targetUserId, $perms, $expiresUnix ?? 0);
                $result['ok'] = (bool) $res['ok'];
                $result['error'] = $res['description'];
                break;

            case 'restrict_media':
                $perms = BotApi::defaultMemberPermissions();
                $perms['can_send_photos'] = false;
                $perms['can_send_videos'] = false;
                $perms['can_send_documents'] = false;
                $perms['can_send_audios'] = false;
                $perms['can_send_voice_notes'] = false;
                $perms['can_send_video_notes'] = false;
                $perms['can_send_other_messages'] = false;
                $res = $this->api->restrictChatMember($chatId, $targetUserId, $perms, $expiresUnix ?? 0);
                $result['ok'] = (bool) $res['ok'];
                $result['error'] = $res['description'];
                break;

            default:
                $result['error'] = 'Unsupported moderation action';
        }

        $status = $result['ok'] ? ($expiresAt !== null && in_array($action, ['mute', 'ban'], true) ? 'active' : 'completed') : 'failed';
        $this->db->execute("
            INSERT INTO `moderation_actions`
            (`chat_id`, `target_user_id`, `actor_user_id`, `action`, `source`, `rule_key`, `reason`, `original_message_id`, `command_message_id`, `duration_seconds`, `issued_at`, `expires_at`, `status`)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ", [
            $chatId,
            $targetUserId,
            $actorUserId,
            $action,
            $source,
            $ruleKey !== '' ? $ruleKey : null,
            mb_substr($reason, 0, 500),
            $originalMessageId,
            $commandMessageId,
            $durationSeconds,
            $issuedAt,
            $expiresAt,
            $status,
        ]);

        $this->audit->record($actorUserId, $chatId, "mod.{$action}", $result['ok'] ? 'ok' : 'failed', [
            'target_user_id' => $targetUserId,
            'source' => $source,
            'rule_key' => $ruleKey,
            'duration_seconds' => $durationSeconds,
        ]);

        return $result;
    }

    /**
     * Worker job: restore permissions for expired temporary mutes and bans.
     * @return array{unmuted: int, unbanned: int}
     */
    public function processExpirations(int $limit = 50): array
    {
        $unmuted = 0;
        $unbanned = 0;

        $expiredMutes = $this->db->fetchAll("
            SELECT `id`, `chat_id`, `user_id` FROM `user_mutes`
            WHERE `is_active` = 1 AND `expires_at` IS NOT NULL AND `expires_at` <= UTC_TIMESTAMP()
            LIMIT ?
        ", [$limit]);

        foreach ($expiredMutes as $mute) {
            $res = $this->api->restrictChatMember((int) $mute['chat_id'], (int) $mute['user_id'], BotApi::defaultMemberPermissions(), 0);
            $this->db->execute("UPDATE `user_mutes` SET `is_active` = 0 WHERE `id` = ?", [$mute['id']]);
            if ($res['ok']) {
                $unmuted++;
            }
        }

        $expiredBans = $this->db->fetchAll("
            SELECT `id`, `chat_id`, `user_id` FROM `user_bans`
            WHERE `is_active` = 1 AND `expires_at` IS NOT NULL AND `expires_at` <= UTC_TIMESTAMP()
            LIMIT ?
        ", [$limit]);

        foreach ($expiredBans as $ban) {
            $res = $this->api->unbanChatMember((int) $ban['chat_id'], (int) $ban['user_id'], true);
            $this->db->execute("UPDATE `user_bans` SET `is_active` = 0 WHERE `id` = ?", [$ban['id']]);
            if ($res['ok']) {
                $unbanned++;
            }
        }

        return ['unmuted' => $unmuted, 'unbanned' => $unbanned];
    }
}
