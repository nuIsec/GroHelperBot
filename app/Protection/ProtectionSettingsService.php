<?php

declare(strict_types=1);

namespace App\Protection;

use App\Database\Database;
use InvalidArgumentException;

/**
 * Single authoritative database settings service shared by BOTH:
 * - The normal Protection Settings Telegram menus
 * - The Private AI Configuration Assistant
 * Always reads fresh from MySQL (no stale in-memory cache) and verifies every update.
 */
final class ProtectionSettingsService
{
    private const PROTECTION_COLUMNS = [
        'captcha_enabled', 'antispam_enabled', 'antispam_duplicates', 'antispam_ads',
        'antispam_forwards', 'antispam_duplicate_threshold', 'antispam_window_seconds',
        'antispam_action', 'antispam_mute_seconds',
        'antiflood_enabled', 'antiflood_max_messages', 'antiflood_window_seconds',
        'antiflood_repeat_chars_enabled', 'antiflood_max_repeat_chars',
        'antiflood_emoji_enabled', 'antiflood_max_emojis', 'antiflood_action', 'antiflood_mute_seconds',
        'antiraid_enabled', 'antiraid_join_threshold', 'antiraid_window_seconds',
        'antiraid_baseline_multiplier', 'antiraid_lockdown_seconds', 'antiraid_escalate_captcha',
        'links_enabled', 'media_enabled',
        'profanity_enabled', 'profanity_strict_obfuscation', 'profanity_fold_ta_marbuta',
        'profanity_arabizi_enabled', 'profanity_action', 'profanity_max_warnings', 'profanity_mute_seconds',
        'account_enabled', 'account_block_no_username', 'account_block_bots',
        'account_block_suspicious_name', 'account_block_unauthorized_invites', 'account_action',
        'permissions_enabled', 'new_member_restrict_seconds',
        'new_member_block_links', 'new_member_block_media', 'new_member_block_forwards',
        'advanced_enabled', 'block_forwards', 'block_channel_forwards',
        'block_mentions_enabled', 'max_mentions', 'block_polls', 'block_impersonation',
        'cleanup_service_messages', 'custom_keywords_enabled',
        'max_warnings_global', 'warning_escalation_action', 'warning_mute_seconds',
    ];

    private const MEDIA_COLUMNS = [
        'block_photo', 'block_video', 'block_animation', 'block_sticker', 'block_document',
        'block_audio', 'block_voice', 'block_video_note', 'block_contact', 'block_location',
        'block_poll', 'block_new_members', 'restrict_during_captcha', 'action', 'mute_seconds',
    ];

    private const LINK_COLUMNS = [
        'block_external_urls', 'block_tg_invites', 'block_tg_channels', 'block_tg_groups',
        'block_shorteners', 'block_suspicious_redirects', 'action', 'mute_seconds',
    ];

    private const CAPTCHA_COLUMNS = [
        'enabled', 'mode', 'timeout_seconds', 'max_attempts', 'fail_action',
        'mute_duration_seconds', 'restrict_until_verified', 'delete_on_resolve', 'exempt_trusted',
        'custom_question', 'custom_answer',
    ];

    private Database $db;

    public function __construct(Database $db)
    {
        $this->db = $db;
    }

    public function ensureGroupRows(int $chatId): void
    {
        $this->db->execute("INSERT IGNORE INTO `group_settings` (`chat_id`) VALUES (?)", [$chatId]);
        $this->db->execute("INSERT IGNORE INTO `protection_settings` (`chat_id`) VALUES (?)", [$chatId]);
        $this->db->execute("INSERT IGNORE INTO `media_protection_settings` (`chat_id`) VALUES (?)", [$chatId]);
        $this->db->execute("INSERT IGNORE INTO `link_protection_settings` (`chat_id`) VALUES (?)", [$chatId]);
        $this->db->execute("INSERT IGNORE INTO `captcha_settings` (`chat_id`) VALUES (?)", [$chatId]);
        $this->db->execute("INSERT IGNORE INTO `ai_settings` (`chat_id`) VALUES (?)", [$chatId]);
        $this->db->execute("INSERT IGNORE INTO `ai_interaction_settings` (`chat_id`) VALUES (?)", [$chatId]);
        $this->db->execute("INSERT IGNORE INTO `welcome_settings` (`chat_id`) VALUES (?)", [$chatId]);
        $this->db->execute("INSERT IGNORE INTO `goodbye_settings` (`chat_id`) VALUES (?)", [$chatId]);
    }

    /** @return array<string, mixed> */
    public function getProtection(int $chatId): array
    {
        $this->ensureGroupRows($chatId);
        return $this->db->fetchOne("SELECT * FROM `protection_settings` WHERE `chat_id` = ?", [$chatId]) ?? [];
    }

    /** @return array<string, mixed> */
    public function getMedia(int $chatId): array
    {
        $this->ensureGroupRows($chatId);
        return $this->db->fetchOne("SELECT * FROM `media_protection_settings` WHERE `chat_id` = ?", [$chatId]) ?? [];
    }

    /** @return array<string, mixed> */
    public function getLinks(int $chatId): array
    {
        $this->ensureGroupRows($chatId);
        return $this->db->fetchOne("SELECT * FROM `link_protection_settings` WHERE `chat_id` = ?", [$chatId]) ?? [];
    }

    /** @return array<string, mixed> */
    public function getCaptcha(int $chatId): array
    {
        $this->ensureGroupRows($chatId);
        return $this->db->fetchOne("SELECT * FROM `captcha_settings` WHERE `chat_id` = ?", [$chatId]) ?? [];
    }

    /**
     * Update a whitelisted column and READ IT BACK from MySQL to verify persistence.
     */
    public function updateProtectionField(int $chatId, string $column, int|string|float $value): bool
    {
        if (!in_array($column, self::PROTECTION_COLUMNS, true)) {
            throw new InvalidArgumentException("Disallowed protection column: {$column}");
        }
        $this->ensureGroupRows($chatId);
        $this->db->execute("UPDATE `protection_settings` SET `{$column}` = ? WHERE `chat_id` = ?", [$value, $chatId]);
        $saved = $this->db->scalar("SELECT `{$column}` FROM `protection_settings` WHERE `chat_id` = ?", [$chatId]);
        return (string) $saved === (string) $value;
    }

    public function updateMediaField(int $chatId, string $column, int|string $value): bool
    {
        if (!in_array($column, self::MEDIA_COLUMNS, true)) {
            throw new InvalidArgumentException("Disallowed media column: {$column}");
        }
        $this->ensureGroupRows($chatId);
        $this->db->execute("UPDATE `media_protection_settings` SET `{$column}` = ? WHERE `chat_id` = ?", [$value, $chatId]);
        // Synchronize master media_enabled switch automatically when turning on a specific media block
        if (str_starts_with($column, 'block_') && (int) $value === 1) {
            $this->db->execute("UPDATE `protection_settings` SET `media_enabled` = 1 WHERE `chat_id` = ?", [$chatId]);
        }
        $saved = $this->db->scalar("SELECT `{$column}` FROM `media_protection_settings` WHERE `chat_id` = ?", [$chatId]);
        return (string) $saved === (string) $value;
    }

    public function updateLinkField(int $chatId, string $column, int|string $value): bool
    {
        if (!in_array($column, self::LINK_COLUMNS, true)) {
            throw new InvalidArgumentException("Disallowed link column: {$column}");
        }
        $this->ensureGroupRows($chatId);
        $this->db->execute("UPDATE `link_protection_settings` SET `{$column}` = ? WHERE `chat_id` = ?", [$value, $chatId]);
        if (str_starts_with($column, 'block_') && (int) $value === 1) {
            $this->db->execute("UPDATE `protection_settings` SET `links_enabled` = 1 WHERE `chat_id` = ?", [$chatId]);
        }
        $saved = $this->db->scalar("SELECT `{$column}` FROM `link_protection_settings` WHERE `chat_id` = ?", [$chatId]);
        return (string) $saved === (string) $value;
    }

    public function updateCaptchaField(int $chatId, string $column, int|string|null $value): bool
    {
        if (!in_array($column, self::CAPTCHA_COLUMNS, true)) {
            throw new InvalidArgumentException("Disallowed captcha column: {$column}");
        }
        $this->ensureGroupRows($chatId);
        $this->db->execute("UPDATE `captcha_settings` SET `{$column}` = ? WHERE `chat_id` = ?", [$value, $chatId]);
        if ($column === 'enabled') {
            $this->db->execute("UPDATE `protection_settings` SET `captcha_enabled` = ? WHERE `chat_id` = ?", [(int) $value, $chatId]);
        }
        $saved = $this->db->scalar("SELECT `{$column}` FROM `captcha_settings` WHERE `chat_id` = ?", [$chatId]);
        return (string) $saved === (string) $value;
    }

    /**
     * Toggle a boolean column in any of the 4 protection tables and return the verified new value.
     */
    public function toggle(int $chatId, string $table, string $column): bool
    {
        $row = match ($table) {
            'protection' => $this->getProtection($chatId),
            'media' => $this->getMedia($chatId),
            'links' => $this->getLinks($chatId),
            'captcha' => $this->getCaptcha($chatId),
            default => throw new InvalidArgumentException("Unknown settings table: {$table}"),
        };
        $newVal = ((int) ($row[$column] ?? 0)) === 1 ? 0 : 1;
        match ($table) {
            'protection' => $this->updateProtectionField($chatId, $column, $newVal),
            'media' => $this->updateMediaField($chatId, $column, $newVal),
            'links' => $this->updateLinkField($chatId, $column, $newVal),
            'captcha' => $this->updateCaptchaField($chatId, $column, $newVal),
        };
        return $newVal === 1;
    }
}
