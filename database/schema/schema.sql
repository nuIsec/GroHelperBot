-- Al-Haris PHP Telegram Bot — Consolidated Schema Reference (MySQL 8.0+ / MariaDB 10.4+)
-- Generated directly from database/migrations/001..005 so schema.sql stays in sync with php migrate.php.
-- NOTE: In production, execute `php migrate.php` to apply versioned idempotent migrations & starter seeds.
-- All tables use InnoDB and utf8mb4_unicode_ci for full Arabic, Emoji, CJK, Cyrillic, and Latin support.

SET NAMES utf8mb4;
SET time_zone = '+00:00';

CREATE TABLE IF NOT EXISTS `migrations` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `name` VARCHAR(150) NOT NULL,
    `batch` INT UNSIGNED NOT NULL DEFAULT 1,
    `applied_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_migrations_name` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================================================
-- Migration: 001_create_core_tables.php
-- =============================================================================

CREATE TABLE IF NOT EXISTS `users` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `telegram_id` BIGINT NOT NULL,
    `username` VARCHAR(64) NULL,
    `first_name` VARCHAR(255) NOT NULL DEFAULT '',
    `last_name` VARCHAR(255) NULL,
    `language` VARCHAR(8) NOT NULL DEFAULT 'ar',
    `language_explicit` TINYINT(1) NOT NULL DEFAULT 0,
    `is_bot` TINYINT(1) NOT NULL DEFAULT 0,
    `is_super_admin` TINYINT(1) NOT NULL DEFAULT 0,
    `is_banned` TINYINT(1) NOT NULL DEFAULT 0,
    `ban_reason` VARCHAR(500) NULL,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `has_started_private` TINYINT(1) NOT NULL DEFAULT 0,
    `last_seen_at` DATETIME NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_users_telegram_id` (`telegram_id`),
    KEY `idx_users_username` (`username`),
    KEY `idx_users_active_banned` (`is_active`, `is_banned`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `bot_admins` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `user_id` BIGINT NOT NULL,
    `role` ENUM('owner','super_admin','delegated_admin') NOT NULL DEFAULT 'delegated_admin',
    `permissions_json` JSON NULL,
    `added_by` BIGINT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_bot_admins_user_id` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `groups` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `chat_id` BIGINT NOT NULL,
    `title` VARCHAR(255) NOT NULL DEFAULT '',
    `username` VARCHAR(64) NULL,
    `chat_type` ENUM('group','supergroup','channel') NOT NULL DEFAULT 'supergroup',
    `language` VARCHAR(8) NOT NULL DEFAULT 'ar',
    `owner_telegram_id` BIGINT NULL,
    `bot_is_admin` TINYINT(1) NOT NULL DEFAULT 0,
    `bot_permissions_json` JSON NULL,
    `log_channel_id` BIGINT NULL,
    `member_count` INT UNSIGNED NOT NULL DEFAULT 0,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `added_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_groups_chat_id` (`chat_id`),
    KEY `idx_groups_owner` (`owner_telegram_id`),
    KEY `idx_groups_active` (`is_active`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `group_admins` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `chat_id` BIGINT NOT NULL,
    `user_id` BIGINT NOT NULL,
    `status` ENUM('creator','administrator') NOT NULL DEFAULT 'administrator',
    `permissions_json` JSON NULL,
    `custom_title` VARCHAR(64) NULL,
    `synced_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_group_admins_chat_user` (`chat_id`, `user_id`),
    KEY `idx_group_admins_user` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `group_moderators` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `chat_id` BIGINT NOT NULL,
    `user_id` BIGINT NOT NULL,
    `can_warn` TINYINT(1) NOT NULL DEFAULT 1,
    `can_mute` TINYINT(1) NOT NULL DEFAULT 1,
    `can_ban` TINYINT(1) NOT NULL DEFAULT 0,
    `can_kick` TINYINT(1) NOT NULL DEFAULT 1,
    `can_delete` TINYINT(1) NOT NULL DEFAULT 1,
    `can_use_ai` TINYINT(1) NOT NULL DEFAULT 0,
    `can_edit_settings` TINYINT(1) NOT NULL DEFAULT 0,
    `added_by` BIGINT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_group_moderators_chat_user` (`chat_id`, `user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `group_settings` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `chat_id` BIGINT NOT NULL,
    `delete_group_commands` TINYINT(1) NOT NULL DEFAULT 1,
    `delete_service_messages` TINYINT(1) NOT NULL DEFAULT 1,
    `auto_replies_enabled` TINYINT(1) NOT NULL DEFAULT 0,
    `welcome_enabled` TINYINT(1) NOT NULL DEFAULT 1,
    `goodbye_enabled` TINYINT(1) NOT NULL DEFAULT 0,
    `log_to_channel` TINYINT(1) NOT NULL DEFAULT 0,
    `rules_text_json` JSON NULL,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_group_settings_chat_id` (`chat_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `trusted_users` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `chat_id` BIGINT NOT NULL,
    `user_id` BIGINT NOT NULL,
    `note` VARCHAR(255) NULL,
    `added_by` BIGINT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_trusted_chat_user` (`chat_id`, `user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `exempted_users` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `chat_id` BIGINT NOT NULL,
    `user_id` BIGINT NOT NULL,
    `scope` VARCHAR(32) NOT NULL DEFAULT 'all',
    `added_by` BIGINT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_exempt_chat_user_scope` (`chat_id`, `user_id`, `scope`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `bot_settings` (
    `setting_key` VARCHAR(100) NOT NULL,
    `setting_value` MEDIUMTEXT NULL,
    `value_type` ENUM('string','bool','int','json') NOT NULL DEFAULT 'string',
    `updated_by` BIGINT NULL,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`setting_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `translations` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `lang` VARCHAR(8) NOT NULL,
    `trans_key` VARCHAR(150) NOT NULL,
    `trans_value` TEXT NOT NULL,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_translations_lang_key` (`lang`, `trans_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `processed_updates` (
    `update_id` BIGINT NOT NULL,
    `chat_id` BIGINT NULL,
    `update_type` VARCHAR(40) NOT NULL DEFAULT 'unknown',
    `processed_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`update_id`),
    KEY `idx_processed_updates_at` (`processed_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `conversation_states` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `user_id` BIGINT NOT NULL,
    `chat_id` BIGINT NOT NULL,
    `state` VARCHAR(80) NOT NULL,
    `payload_json` JSON NULL,
    `expires_at` DATETIME NOT NULL,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_conv_user_chat` (`user_id`, `chat_id`),
    KEY `idx_conv_expires` (`expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `callback_tokens` (
    `token` CHAR(16) NOT NULL,
    `actor_user_id` BIGINT NOT NULL,
    `chat_id` BIGINT NULL,
    `action` VARCHAR(80) NOT NULL,
    `payload_json` JSON NULL,
    `is_single_use` TINYINT(1) NOT NULL DEFAULT 0,
    `used_at` DATETIME NULL,
    `expires_at` DATETIME NOT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`token`),
    KEY `idx_cb_tokens_expires` (`expires_at`),
    KEY `idx_cb_tokens_actor` (`actor_user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================================================
-- Migration: 002_create_protection_tables.php
-- =============================================================================

CREATE TABLE IF NOT EXISTS `protection_settings` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `chat_id` BIGINT NOT NULL,
    -- Independent module master switches (checked fresh before ANY punishment)
    `captcha_enabled` TINYINT(1) NOT NULL DEFAULT 0,
    `antispam_enabled` TINYINT(1) NOT NULL DEFAULT 0,
    `antispam_duplicates` TINYINT(1) NOT NULL DEFAULT 1,
    `antispam_ads` TINYINT(1) NOT NULL DEFAULT 1,
    `antispam_forwards` TINYINT(1) NOT NULL DEFAULT 0,
    `antispam_duplicate_threshold` TINYINT UNSIGNED NOT NULL DEFAULT 2,
    `antispam_window_seconds` SMALLINT UNSIGNED NOT NULL DEFAULT 30,
    `antispam_action` ENUM('delete','warn','mute','ban','log_only') NOT NULL DEFAULT 'warn',
    `antispam_mute_seconds` INT UNSIGNED NOT NULL DEFAULT 3600,

    `antiflood_enabled` TINYINT(1) NOT NULL DEFAULT 0,
    `antiflood_max_messages` TINYINT UNSIGNED NOT NULL DEFAULT 7,
    `antiflood_window_seconds` SMALLINT UNSIGNED NOT NULL DEFAULT 10,
    `antiflood_repeat_chars_enabled` TINYINT(1) NOT NULL DEFAULT 1,
    `antiflood_max_repeat_chars` TINYINT UNSIGNED NOT NULL DEFAULT 8,
    `antiflood_emoji_enabled` TINYINT(1) NOT NULL DEFAULT 1,
    `antiflood_max_emojis` TINYINT UNSIGNED NOT NULL DEFAULT 15,
    `antiflood_action` ENUM('delete','warn','mute','ban','log_only') NOT NULL DEFAULT 'mute',
    `antiflood_mute_seconds` INT UNSIGNED NOT NULL DEFAULT 600,

    `antiraid_enabled` TINYINT(1) NOT NULL DEFAULT 0,
    `antiraid_join_threshold` SMALLINT UNSIGNED NOT NULL DEFAULT 10,
    `antiraid_window_seconds` SMALLINT UNSIGNED NOT NULL DEFAULT 30,
    `antiraid_baseline_multiplier` DECIMAL(4,2) NOT NULL DEFAULT 3.00,
    `antiraid_lockdown_seconds` INT UNSIGNED NOT NULL DEFAULT 600,
    `antiraid_escalate_captcha` TINYINT(1) NOT NULL DEFAULT 1,
    `antiraid_lockdown_until` DATETIME NULL,

    `links_enabled` TINYINT(1) NOT NULL DEFAULT 0,
    `media_enabled` TINYINT(1) NOT NULL DEFAULT 0,

    `profanity_enabled` TINYINT(1) NOT NULL DEFAULT 0,
    `profanity_strict_obfuscation` TINYINT(1) NOT NULL DEFAULT 1,
    `profanity_fold_ta_marbuta` TINYINT(1) NOT NULL DEFAULT 0,
    `profanity_arabizi_enabled` TINYINT(1) NOT NULL DEFAULT 1,
    `profanity_action` ENUM('delete','warn','mute','ban','log_only') NOT NULL DEFAULT 'warn',
    `profanity_max_warnings` TINYINT UNSIGNED NOT NULL DEFAULT 3,
    `profanity_mute_seconds` INT UNSIGNED NOT NULL DEFAULT 3600,

    `account_enabled` TINYINT(1) NOT NULL DEFAULT 0,
    `account_block_no_username` TINYINT(1) NOT NULL DEFAULT 0,
    `account_block_bots` TINYINT(1) NOT NULL DEFAULT 1,
    `account_block_suspicious_name` TINYINT(1) NOT NULL DEFAULT 0,
    `account_block_unauthorized_invites` TINYINT(1) NOT NULL DEFAULT 0,
    `account_action` ENUM('delete','warn','mute','kick','ban','log_only') NOT NULL DEFAULT 'kick',

    `permissions_enabled` TINYINT(1) NOT NULL DEFAULT 0,
    `new_member_restrict_seconds` INT UNSIGNED NOT NULL DEFAULT 0,
    `new_member_block_links` TINYINT(1) NOT NULL DEFAULT 1,
    `new_member_block_media` TINYINT(1) NOT NULL DEFAULT 1,
    `new_member_block_forwards` TINYINT(1) NOT NULL DEFAULT 1,

    `advanced_enabled` TINYINT(1) NOT NULL DEFAULT 0,
    `block_forwards` TINYINT(1) NOT NULL DEFAULT 0,
    `block_channel_forwards` TINYINT(1) NOT NULL DEFAULT 0,
    `block_mentions_enabled` TINYINT(1) NOT NULL DEFAULT 0,
    `max_mentions` TINYINT UNSIGNED NOT NULL DEFAULT 5,
    `block_polls` TINYINT(1) NOT NULL DEFAULT 0,
    `block_impersonation` TINYINT(1) NOT NULL DEFAULT 0,
    `cleanup_service_messages` TINYINT(1) NOT NULL DEFAULT 1,
    `custom_keywords_enabled` TINYINT(1) NOT NULL DEFAULT 0,
    `max_warnings_global` TINYINT UNSIGNED NOT NULL DEFAULT 3,
    `warning_escalation_action` ENUM('mute','kick','ban') NOT NULL DEFAULT 'mute',
    `warning_mute_seconds` INT UNSIGNED NOT NULL DEFAULT 3600,

    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_protection_chat_id` (`chat_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `media_protection_settings` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `chat_id` BIGINT NOT NULL,
    `block_photo` TINYINT(1) NOT NULL DEFAULT 0,
    `block_video` TINYINT(1) NOT NULL DEFAULT 0,
    `block_animation` TINYINT(1) NOT NULL DEFAULT 0,
    `block_sticker` TINYINT(1) NOT NULL DEFAULT 0,
    `block_document` TINYINT(1) NOT NULL DEFAULT 0,
    `block_audio` TINYINT(1) NOT NULL DEFAULT 0,
    `block_voice` TINYINT(1) NOT NULL DEFAULT 0,
    `block_video_note` TINYINT(1) NOT NULL DEFAULT 0,
    `block_contact` TINYINT(1) NOT NULL DEFAULT 0,
    `block_location` TINYINT(1) NOT NULL DEFAULT 0,
    `block_poll` TINYINT(1) NOT NULL DEFAULT 0,
    `block_new_members` TINYINT(1) NOT NULL DEFAULT 0,
    `restrict_during_captcha` TINYINT(1) NOT NULL DEFAULT 1,
    `action` ENUM('delete','warn','mute','ban','log_only') NOT NULL DEFAULT 'delete',
    `mute_seconds` INT UNSIGNED NOT NULL DEFAULT 1800,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_media_prot_chat_id` (`chat_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `link_protection_settings` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `chat_id` BIGINT NOT NULL,
    `block_external_urls` TINYINT(1) NOT NULL DEFAULT 1,
    `block_tg_invites` TINYINT(1) NOT NULL DEFAULT 1,
    `block_tg_channels` TINYINT(1) NOT NULL DEFAULT 0,
    `block_tg_groups` TINYINT(1) NOT NULL DEFAULT 1,
    `block_shorteners` TINYINT(1) NOT NULL DEFAULT 1,
    `block_suspicious_redirects` TINYINT(1) NOT NULL DEFAULT 1,
    `action` ENUM('delete','warn','mute','ban','log_only') NOT NULL DEFAULT 'delete',
    `mute_seconds` INT UNSIGNED NOT NULL DEFAULT 3600,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_link_prot_chat_id` (`chat_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `captcha_settings` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `chat_id` BIGINT NOT NULL,
    `enabled` TINYINT(1) NOT NULL DEFAULT 0,
    `mode` ENUM('math','digits','text','button','multiple_choice','custom_question') NOT NULL DEFAULT 'math',
    `timeout_seconds` SMALLINT UNSIGNED NOT NULL DEFAULT 120,
    `max_attempts` TINYINT UNSIGNED NOT NULL DEFAULT 3,
    `fail_action` ENUM('kick','mute','review') NOT NULL DEFAULT 'kick',
    `mute_duration_seconds` INT UNSIGNED NOT NULL DEFAULT 3600,
    `restrict_until_verified` TINYINT(1) NOT NULL DEFAULT 1,
    `delete_on_resolve` TINYINT(1) NOT NULL DEFAULT 1,
    `exempt_trusted` TINYINT(1) NOT NULL DEFAULT 1,
    `custom_question` VARCHAR(500) NULL,
    `custom_answer` VARCHAR(255) NULL,
    `custom_message_json` JSON NULL,
    `button_label_json` JSON NULL,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_captcha_settings_chat_id` (`chat_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `captcha_challenges` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `challenge_uid` CHAR(16) NOT NULL,
    `chat_id` BIGINT NOT NULL,
    `user_id` BIGINT NOT NULL,
    `mode` ENUM('math','digits','text','button','multiple_choice','custom_question') NOT NULL,
    `question_text` VARCHAR(500) NOT NULL,
    `expected_answer_hash` VARCHAR(128) NOT NULL,
    `options_json` JSON NULL,
    `attempts` TINYINT UNSIGNED NOT NULL DEFAULT 0,
    `max_attempts` TINYINT UNSIGNED NOT NULL DEFAULT 3,
    `status` ENUM('pending','verified','failed','expired','cancelled') NOT NULL DEFAULT 'pending',
    `message_id` BIGINT NULL,
    `active_lock` TINYINT UNSIGNED GENERATED ALWAYS AS (CASE WHEN `status` = 'pending' THEN 1 ELSE NULL END) STORED,
    `expires_at` DATETIME NOT NULL,
    `resolved_at` DATETIME NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_captcha_challenge_uid` (`challenge_uid`),
    UNIQUE KEY `uq_captcha_active_member` (`chat_id`, `user_id`, `active_lock`),
    KEY `idx_captcha_pending_expires` (`status`, `expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `flood_events` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `chat_id` BIGINT NOT NULL,
    `user_id` BIGINT NOT NULL,
    `message_id` BIGINT NOT NULL,
    `media_group_id` VARCHAR(64) NULL,
    `content_hash` CHAR(64) NULL,
    `is_forward` TINYINT(1) NOT NULL DEFAULT 0,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_flood_chat_user_time` (`chat_id`, `user_id`, `created_at`),
    KEY `idx_flood_hash` (`chat_id`, `user_id`, `content_hash`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `raid_events` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `chat_id` BIGINT NOT NULL,
    `user_id` BIGINT NOT NULL,
    `invite_source` VARCHAR(255) NULL,
    `joined_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_raid_chat_time` (`chat_id`, `joined_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `banned_words` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `chat_id` BIGINT NULL,
    `list_name` VARCHAR(64) NOT NULL DEFAULT 'default',
    `word` VARCHAR(255) NOT NULL,
    `normalized_word` VARCHAR(255) NOT NULL,
    `language` VARCHAR(8) NOT NULL DEFAULT 'all',
    `is_regex` TINYINT(1) NOT NULL DEFAULT 0,
    `severity` ENUM('low','medium','high') NOT NULL DEFAULT 'medium',
    `action` ENUM('delete','warn','mute','ban') NOT NULL DEFAULT 'warn',
    `added_by` BIGINT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_banned_words_chat` (`chat_id`, `list_name`),
    KEY `idx_banned_words_norm` (`normalized_word`(100))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `allowed_words` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `chat_id` BIGINT NULL,
    `word` VARCHAR(255) NOT NULL,
    `normalized_word` VARCHAR(255) NOT NULL,
    `added_by` BIGINT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_allowed_words_chat` (`chat_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `allowed_domains` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `chat_id` BIGINT NOT NULL,
    `domain` VARCHAR(255) NOT NULL,
    `added_by` BIGINT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_allowed_domain_chat` (`chat_id`, `domain`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `blocked_domains` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `chat_id` BIGINT NOT NULL,
    `domain` VARCHAR(255) NOT NULL,
    `added_by` BIGINT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_blocked_domain_chat` (`chat_id`, `domain`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `custom_rules` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `chat_id` BIGINT NOT NULL,
    `rule_name` VARCHAR(120) NOT NULL,
    `match_type` ENUM('contains','exact','regex','starts_with') NOT NULL DEFAULT 'contains',
    `pattern` VARCHAR(500) NOT NULL,
    `action` ENUM('delete','warn','mute','ban','reply') NOT NULL DEFAULT 'delete',
    `action_value` VARCHAR(500) NULL,
    `is_enabled` TINYINT(1) NOT NULL DEFAULT 1,
    `added_by` BIGINT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_custom_rules_chat_enabled` (`chat_id`, `is_enabled`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================================================
-- Migration: 003_create_ai_tables.php
-- =============================================================================

CREATE TABLE IF NOT EXISTS `ai_providers` (
    `provider_code` VARCHAR(32) NOT NULL,
    `display_name` VARCHAR(80) NOT NULL,
    `api_base` VARCHAR(255) NOT NULL,
    `default_model` VARCHAR(120) NOT NULL,
    `is_enabled` TINYINT(1) NOT NULL DEFAULT 1,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`provider_code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `ai_api_keys` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `owner_user_id` BIGINT NOT NULL,
    `provider_code` VARCHAR(32) NOT NULL,
    `label` VARCHAR(80) NOT NULL DEFAULT 'Default Key',
    `encrypted_key` TEXT NOT NULL,
    `key_iv` VARCHAR(64) NOT NULL,
    `key_tag` VARCHAR(64) NOT NULL,
    `key_last4` CHAR(4) NOT NULL,
    `preferred_model` VARCHAR(120) NULL,
    `is_default` TINYINT(1) NOT NULL DEFAULT 0,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `priority` TINYINT UNSIGNED NOT NULL DEFAULT 10,
    `rate_limit_per_min` SMALLINT UNSIGNED NOT NULL DEFAULT 20,
    `last_tested_at` DATETIME NULL,
    `last_test_ok` TINYINT(1) NULL,
    `failure_count` INT UNSIGNED NOT NULL DEFAULT 0,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_ai_keys_owner_provider` (`owner_user_id`, `provider_code`, `is_active`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `ai_settings` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `chat_id` BIGINT NOT NULL,
    `enabled` TINYINT(1) NOT NULL DEFAULT 0,
    `mode` ENUM('autonomous','admin_only','selected_mods','hybrid') NOT NULL DEFAULT 'hybrid',
    `provider_code` VARCHAR(32) NOT NULL DEFAULT 'gemini',
    `model` VARCHAR(120) NULL,
    `key_owner_user_id` BIGINT NULL,
    `response_language` VARCHAR(8) NULL,
    `personality` TEXT NULL,
    `strictness` ENUM('low','balanced','strict') NOT NULL DEFAULT 'balanced',
    `allowed_topics` TEXT NULL,
    `prohibited_content` TEXT NULL,
    `custom_rules` TEXT NULL,
    `warning_style` ENUM('polite','firm','concise') NOT NULL DEFAULT 'polite',
    `confidence_threshold` DECIMAL(3,2) NOT NULL DEFAULT 0.78,
    `moderate_categories_json` JSON NULL,
    `auto_delete` TINYINT(1) NOT NULL DEFAULT 1,
    `auto_warn` TINYINT(1) NOT NULL DEFAULT 1,
    `max_warnings` TINYINT UNSIGNED NOT NULL DEFAULT 3,
    `mute_duration_seconds` INT UNSIGNED NOT NULL DEFAULT 3600,
    `ban_threshold` TINYINT UNSIGNED NOT NULL DEFAULT 6,
    `exempt_admins` TINYINT(1) NOT NULL DEFAULT 1,
    `delete_mod_command` TINYINT(1) NOT NULL DEFAULT 1,
    `delete_target_message` TINYINT(1) NOT NULL DEFAULT 1,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_ai_settings_chat_id` (`chat_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `ai_group_assignments` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `chat_id` BIGINT NOT NULL,
    `key_owner_user_id` BIGINT NOT NULL,
    `primary_provider` VARCHAR(32) NOT NULL,
    `fallback_providers_json` JSON NULL,
    `assigned_by` BIGINT NOT NULL,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_ai_group_assign` (`chat_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `ai_permissions` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `chat_id` BIGINT NOT NULL,
    `user_id` BIGINT NOT NULL,
    `allowed_actions_json` JSON NULL,
    `granted_by` BIGINT NOT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_ai_perm_chat_user` (`chat_id`, `user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `ai_interaction_settings` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `chat_id` BIGINT NOT NULL,
    `enabled` TINYINT(1) NOT NULL DEFAULT 0,
    `auto_greetings` TINYINT(1) NOT NULL DEFAULT 1,
    `reply_to_greetings` TINYINT(1) NOT NULL DEFAULT 1,
    `reply_to_questions` TINYINT(1) NOT NULL DEFAULT 0,
    `frequency_pct` TINYINT UNSIGNED NOT NULL DEFAULT 30,
    `cooldown_seconds` SMALLINT UNSIGNED NOT NULL DEFAULT 45,
    `max_replies_per_hour` SMALLINT UNSIGNED NOT NULL DEFAULT 20,
    `quiet_mode` TINYINT(1) NOT NULL DEFAULT 0,
    `allowed_languages_json` JSON NULL,
    `personality_tone` VARCHAR(40) NOT NULL DEFAULT 'friendly',
    `exempt_users_json` JSON NULL,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_ai_interaction_chat_id` (`chat_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `ai_moderation_logs` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `chat_id` BIGINT NOT NULL,
    `user_id` BIGINT NULL,
    `message_id` BIGINT NULL,
    `provider_code` VARCHAR(32) NOT NULL,
    `model` VARCHAR(120) NOT NULL,
    `request_type` ENUM('auto_moderation','moderator_command','private_assistant','social_reply') NOT NULL,
    `category` VARCHAR(64) NULL,
    `confidence` DECIMAL(4,3) NULL,
    `decision` VARCHAR(40) NOT NULL,
    `action_taken` VARCHAR(64) NULL,
    `latency_ms` INT UNSIGNED NOT NULL DEFAULT 0,
    `error_message` VARCHAR(255) NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_ai_logs_chat_time` (`chat_id`, `created_at`),
    KEY `idx_ai_logs_type` (`request_type`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================================================
-- Migration: 004_create_automation_and_logs_tables.php
-- =============================================================================

CREATE TABLE IF NOT EXISTS `moderation_actions` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `chat_id` BIGINT NOT NULL,
    `target_user_id` BIGINT NOT NULL,
    `actor_user_id` BIGINT NULL,
    `action` ENUM('warn','unwarn','mute','unmute','ban','unban','kick','delete','restrict_links','restrict_media') NOT NULL,
    `source` ENUM('manual','protection','ai_auto','ai_command','captcha','system') NOT NULL DEFAULT 'manual',
    `rule_key` VARCHAR(64) NULL,
    `reason` VARCHAR(500) NULL,
    `original_message_id` BIGINT NULL,
    `command_message_id` BIGINT NULL,
    `duration_seconds` INT UNSIGNED NULL,
    `issued_at` DATETIME NOT NULL,
    `expires_at` DATETIME NULL,
    `status` ENUM('active','expired','reverted','failed','completed') NOT NULL DEFAULT 'completed',
    `reverted_at` DATETIME NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_mod_actions_chat_target` (`chat_id`, `target_user_id`, `created_at`),
    KEY `idx_mod_actions_active_exp` (`status`, `expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `user_warnings` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `chat_id` BIGINT NOT NULL,
    `user_id` BIGINT NOT NULL,
    `issued_by` BIGINT NULL,
    `source` VARCHAR(32) NOT NULL DEFAULT 'manual',
    `reason` VARCHAR(500) NULL,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `expires_at` DATETIME NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_warnings_chat_user_active` (`chat_id`, `user_id`, `is_active`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `user_mutes` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `chat_id` BIGINT NOT NULL,
    `user_id` BIGINT NOT NULL,
    `issued_by` BIGINT NULL,
    `reason` VARCHAR(500) NULL,
    `issued_at` DATETIME NOT NULL,
    `expires_at` DATETIME NULL,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_mutes_active_exp` (`is_active`, `expires_at`),
    KEY `idx_mutes_chat_user` (`chat_id`, `user_id`, `is_active`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `user_bans` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `chat_id` BIGINT NOT NULL,
    `user_id` BIGINT NOT NULL,
    `issued_by` BIGINT NULL,
    `reason` VARCHAR(500) NULL,
    `issued_at` DATETIME NOT NULL,
    `expires_at` DATETIME NULL,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_bans_active_exp` (`is_active`, `expires_at`),
    KEY `idx_bans_chat_user` (`chat_id`, `user_id`, `is_active`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `mandatory_subscriptions` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `source_type` ENUM('channel','group','website') NOT NULL DEFAULT 'channel',
    `chat_id` BIGINT NULL,
    `username` VARCHAR(100) NULL,
    `title` VARCHAR(255) NOT NULL DEFAULT '',
    `invite_url` VARCHAR(500) NOT NULL,
    `bot_is_admin` TINYINT(1) NOT NULL DEFAULT 0,
    `is_verified` TINYINT(1) NOT NULL DEFAULT 0,
    `is_active` TINYINT(1) NOT NULL DEFAULT 0,
    `sort_order` INT NOT NULL DEFAULT 0,
    `added_by` BIGINT NULL,
    `verified_at` DATETIME NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_mand_sub_chat_id` (`chat_id`),
    KEY `idx_mand_sub_active` (`is_active`, `sort_order`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `broadcasts` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `created_by` BIGINT NOT NULL,
    `target_type` ENUM('all_users','selected_users','groups','channels') NOT NULL DEFAULT 'all_users',
    `content_type` ENUM('text','photo','video','document','forward') NOT NULL DEFAULT 'text',
    `text_body` TEXT NULL,
    `media_file_id` VARCHAR(255) NULL,
    `forward_from_chat_id` BIGINT NULL,
    `forward_message_id` BIGINT NULL,
    `buttons_json` JSON NULL,
    `selected_user_ids_json` JSON NULL,
    `status` ENUM('draft','scheduled','running','completed','cancelled','failed') NOT NULL DEFAULT 'draft',
    `scheduled_at` DATETIME NULL,
    `total_count` INT UNSIGNED NOT NULL DEFAULT 0,
    `sent_count` INT UNSIGNED NOT NULL DEFAULT 0,
    `failed_count` INT UNSIGNED NOT NULL DEFAULT 0,
    `started_at` DATETIME NULL,
    `completed_at` DATETIME NULL,
    `cancelled_at` DATETIME NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_broadcasts_status_sched` (`status`, `scheduled_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `broadcast_recipients` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `broadcast_id` BIGINT UNSIGNED NOT NULL,
    `target_chat_id` BIGINT NOT NULL,
    `status` ENUM('pending','sent','failed','skipped') NOT NULL DEFAULT 'pending',
    `attempts` TINYINT UNSIGNED NOT NULL DEFAULT 0,
    `next_retry_at` DATETIME NULL,
    `last_error` VARCHAR(255) NULL,
    `sent_at` DATETIME NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_bc_recipient` (`broadcast_id`, `target_chat_id`),
    KEY `idx_bc_recipient_status` (`broadcast_id`, `status`, `next_retry_at`),
    CONSTRAINT `fk_bc_recipients_broadcast`
        FOREIGN KEY (`broadcast_id`) REFERENCES `broadcasts` (`id`)
        ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `message_logs` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `chat_id` BIGINT NOT NULL,
    `user_id` BIGINT NULL,
    `message_id` BIGINT NOT NULL,
    `message_type` VARCHAR(32) NOT NULL DEFAULT 'text',
    `action_taken` VARCHAR(32) NULL,
    `rule_triggered` VARCHAR(64) NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_msg_logs_chat_time` (`chat_id`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `audit_logs` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `actor_user_id` BIGINT NULL,
    `chat_id` BIGINT NULL,
    `event_type` VARCHAR(80) NOT NULL,
    `outcome` VARCHAR(32) NOT NULL DEFAULT 'ok',
    `details_json` JSON NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_audit_chat_time` (`chat_id`, `created_at`),
    KEY `idx_audit_event` (`event_type`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `webhook_logs` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `update_id` BIGINT NULL,
    `update_type` VARCHAR(40) NOT NULL DEFAULT 'unknown',
    `status` ENUM('ok','duplicate','rejected','error') NOT NULL DEFAULT 'ok',
    `latency_ms` INT UNSIGNED NOT NULL DEFAULT 0,
    `error_summary` VARCHAR(255) NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_webhook_logs_time` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `scheduled_tasks` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `task_type` VARCHAR(64) NOT NULL,
    `chat_id` BIGINT NULL,
    `target_user_id` BIGINT NULL,
    `payload_json` JSON NULL,
    `run_at` DATETIME NOT NULL,
    `status` ENUM('pending','processing','done','failed','cancelled') NOT NULL DEFAULT 'pending',
    `attempts` TINYINT UNSIGNED NOT NULL DEFAULT 0,
    `last_error` VARCHAR(255) NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_tasks_pending_run` (`status`, `run_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================================================
-- Migration: 005_create_welcome_and_autoreply_tables.php
-- =============================================================================

CREATE TABLE IF NOT EXISTS `welcome_settings` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `chat_id` BIGINT NOT NULL,
    `enabled` TINYINT(1) NOT NULL DEFAULT 1,
    `templates_json` JSON NULL,
    `media_file_id` VARCHAR(255) NULL,
    `media_type` ENUM('none','photo','animation','sticker','video') NOT NULL DEFAULT 'none',
    `buttons_json` JSON NULL,
    `delete_after_seconds` SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    `restrict_new_members` TINYINT(1) NOT NULL DEFAULT 0,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_welcome_settings_chat_id` (`chat_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `goodbye_settings` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `chat_id` BIGINT NOT NULL,
    `enabled` TINYINT(1) NOT NULL DEFAULT 0,
    `templates_json` JSON NULL,
    `delete_after_seconds` SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_goodbye_settings_chat_id` (`chat_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `welcome_events_dedup` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `chat_id` BIGINT NOT NULL,
    `user_id` BIGINT NOT NULL,
    `event_type` ENUM('join','leave') NOT NULL,
    `bucket_minute` INT UNSIGNED NOT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_welcome_event_dedup` (`chat_id`, `user_id`, `event_type`, `bucket_minute`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `auto_replies` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `chat_id` BIGINT NULL,
    `trigger_text` VARCHAR(255) NOT NULL,
    `normalized_trigger` VARCHAR(255) NOT NULL,
    `match_type` ENUM('exact','contains','starts_with','regex') NOT NULL DEFAULT 'contains',
    `language` VARCHAR(8) NOT NULL DEFAULT 'auto',
    `responses_json` JSON NOT NULL,
    `cooldown_seconds` SMALLINT UNSIGNED NOT NULL DEFAULT 15,
    `is_enabled` TINYINT(1) NOT NULL DEFAULT 1,
    `added_by` BIGINT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_auto_replies_chat_enabled` (`chat_id`, `is_enabled`),
    KEY `idx_auto_replies_norm` (`normalized_trigger`(100))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `rate_limits` (
    `rate_key` VARCHAR(160) NOT NULL,
    `hits` INT UNSIGNED NOT NULL DEFAULT 1,
    `window_start` INT UNSIGNED NOT NULL,
    `expires_at` INT UNSIGNED NOT NULL,
    PRIMARY KEY (`rate_key`),
    KEY `idx_rate_limits_exp` (`expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================================================
-- Migration: 006_create_mandatory_sub_acks.php
-- =============================================================================

CREATE TABLE IF NOT EXISTS `mandatory_sub_acks` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `user_id` BIGINT NOT NULL,
    `sub_id` BIGINT UNSIGNED NOT NULL,
    `acked_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_msub_ack_user_sub` (`user_id`, `sub_id`),
    KEY `idx_msub_ack_sub` (`sub_id`),
    CONSTRAINT `fk_msub_ack_sub`
        FOREIGN KEY (`sub_id`) REFERENCES `mandatory_subscriptions` (`id`)
        ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

