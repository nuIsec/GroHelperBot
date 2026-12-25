<?php

declare(strict_types=1);

return [
    'name' => '002_create_protection_tables',
    'up' => static function (\PDO $pdo): void {
        $pdo->exec("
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $pdo->exec("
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $pdo->exec("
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $pdo->exec("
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        // Database-enforced guarantee: at most ONE pending CAPTCHA challenge per (chat_id, user_id)
        $pdo->exec("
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $pdo->exec("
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `raid_events` (
                `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                `chat_id` BIGINT NOT NULL,
                `user_id` BIGINT NOT NULL,
                `invite_source` VARCHAR(255) NULL,
                `joined_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                KEY `idx_raid_chat_time` (`chat_id`, `joined_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $pdo->exec("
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `allowed_words` (
                `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                `chat_id` BIGINT NULL,
                `word` VARCHAR(255) NOT NULL,
                `normalized_word` VARCHAR(255) NOT NULL,
                `added_by` BIGINT NULL,
                `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                KEY `idx_allowed_words_chat` (`chat_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `allowed_domains` (
                `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                `chat_id` BIGINT NOT NULL,
                `domain` VARCHAR(255) NOT NULL,
                `added_by` BIGINT NULL,
                `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uq_allowed_domain_chat` (`chat_id`, `domain`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `blocked_domains` (
                `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                `chat_id` BIGINT NOT NULL,
                `domain` VARCHAR(255) NOT NULL,
                `added_by` BIGINT NULL,
                `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uq_blocked_domain_chat` (`chat_id`, `domain`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $pdo->exec("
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");
    },
];
