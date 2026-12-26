<?php

declare(strict_types=1);

return [
    'name' => '003_create_ai_tables',
    'up' => static function (\PDO $pdo): void {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `ai_providers` (
                `provider_code` VARCHAR(32) NOT NULL,
                `display_name` VARCHAR(80) NOT NULL,
                `api_base` VARCHAR(255) NOT NULL,
                `default_model` VARCHAR(120) NOT NULL,
                `is_enabled` TINYINT(1) NOT NULL DEFAULT 1,
                `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`provider_code`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $seedProviders = [
            ['gemini', 'Google Gemini', 'https://generativelanguage.googleapis.com/v1beta', 'gemini-3.5-flash-lite'],
            ['groq', 'Groq', 'https://api.groq.com/openai/v1', 'llama-3.3-70b-versatile'],
            ['openrouter', 'OpenRouter', 'https://openrouter.ai/api/v1', 'openai/gpt-4o-mini'],
        ];
        $stmt = $pdo->prepare("INSERT IGNORE INTO `ai_providers` (`provider_code`, `display_name`, `api_base`, `default_model`) VALUES (?, ?, ?, ?)");
        foreach ($seedProviders as $provider) {
            $stmt->execute($provider);
        }

        // User-owned encrypted API keys — never shared across users, never logged, never shown in full
        $pdo->exec("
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $pdo->exec("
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $pdo->exec("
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `ai_permissions` (
                `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                `chat_id` BIGINT NOT NULL,
                `user_id` BIGINT NOT NULL,
                `allowed_actions_json` JSON NULL,
                `granted_by` BIGINT NOT NULL,
                `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uq_ai_perm_chat_user` (`chat_id`, `user_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $pdo->exec("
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $pdo->exec("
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");
    },
];
