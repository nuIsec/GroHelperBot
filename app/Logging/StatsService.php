<?php

declare(strict_types=1);

namespace App\Logging;

use App\Database\Database;

final class StatsService
{
    private Database $db;

    public function __construct(Database $db)
    {
        $this->db = $db;
    }

    /** @return array<string, int> */
    public function globalStats(): array
    {
        return [
            'total_users' => (int) $this->db->scalar("SELECT COUNT(*) FROM `users`"),
            'active_users' => (int) $this->db->scalar("SELECT COUNT(*) FROM `users` WHERE `is_active` = 1 AND `is_banned` = 0"),
            'banned_users' => (int) $this->db->scalar("SELECT COUNT(*) FROM `users` WHERE `is_banned` = 1"),
            'total_groups' => (int) $this->db->scalar("SELECT COUNT(*) FROM `groups` WHERE `chat_type` IN ('group','supergroup') AND `is_active` = 1"),
            'total_channels' => (int) $this->db->scalar("SELECT COUNT(*) FROM `groups` WHERE `chat_type` = 'channel' AND `is_active` = 1"),
            'messages_processed' => (int) $this->db->scalar("SELECT COUNT(*) FROM `message_logs`"),
            'messages_deleted' => (int) $this->db->scalar("SELECT COUNT(*) FROM `message_logs` WHERE `action_taken` = 'delete'"),
            'total_warnings' => (int) $this->db->scalar("SELECT COUNT(*) FROM `user_warnings`"),
            'total_mutes' => (int) $this->db->scalar("SELECT COUNT(*) FROM `moderation_actions` WHERE `action` = 'mute' AND `status` IN ('active','completed')"),
            'total_bans' => (int) $this->db->scalar("SELECT COUNT(*) FROM `moderation_actions` WHERE `action` = 'ban' AND `status` IN ('active','completed')"),
            'ai_decisions' => (int) $this->db->scalar("SELECT COUNT(*) FROM `ai_moderation_logs`"),
            'captcha_verified' => (int) $this->db->scalar("SELECT COUNT(*) FROM `captcha_challenges` WHERE `status` = 'verified'"),
        ];
    }

    /** @return array<string, int> */
    public function groupStats(int $chatId): array
    {
        return [
            'messages_processed' => (int) $this->db->scalar("SELECT COUNT(*) FROM `message_logs` WHERE `chat_id` = ?", [$chatId]),
            'messages_deleted' => (int) $this->db->scalar("SELECT COUNT(*) FROM `message_logs` WHERE `chat_id` = ? AND `action_taken` = 'delete'", [$chatId]),
            'total_warnings' => (int) $this->db->scalar("SELECT COUNT(*) FROM `user_warnings` WHERE `chat_id` = ?", [$chatId]),
            'total_mutes' => (int) $this->db->scalar("SELECT COUNT(*) FROM `moderation_actions` WHERE `chat_id` = ? AND `action` = 'mute'", [$chatId]),
            'total_bans' => (int) $this->db->scalar("SELECT COUNT(*) FROM `moderation_actions` WHERE `chat_id` = ? AND `action` = 'ban'", [$chatId]),
            'ai_decisions' => (int) $this->db->scalar("SELECT COUNT(*) FROM `ai_moderation_logs` WHERE `chat_id` = ?", [$chatId]),
            'captcha_verified' => (int) $this->db->scalar("SELECT COUNT(*) FROM `captcha_challenges` WHERE `chat_id` = ? AND `status` = 'verified'", [$chatId]),
        ];
    }
}
