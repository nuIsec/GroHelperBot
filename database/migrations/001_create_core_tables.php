<?php

declare(strict_types=1);

return [
    'name' => '001_create_core_tables',
    'up' => static function (\PDO $pdo): void {
        $pdo->exec("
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $pdo->exec("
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $pdo->exec("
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $pdo->exec("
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $pdo->exec("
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $pdo->exec("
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `trusted_users` (
                `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                `chat_id` BIGINT NOT NULL,
                `user_id` BIGINT NOT NULL,
                `note` VARCHAR(255) NULL,
                `added_by` BIGINT NULL,
                `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uq_trusted_chat_user` (`chat_id`, `user_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `exempted_users` (
                `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                `chat_id` BIGINT NOT NULL,
                `user_id` BIGINT NOT NULL,
                `scope` VARCHAR(32) NOT NULL DEFAULT 'all',
                `added_by` BIGINT NULL,
                `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uq_exempt_chat_user_scope` (`chat_id`, `user_id`, `scope`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `bot_settings` (
                `setting_key` VARCHAR(100) NOT NULL,
                `setting_value` MEDIUMTEXT NULL,
                `value_type` ENUM('string','bool','int','json') NOT NULL DEFAULT 'string',
                `updated_by` BIGINT NULL,
                `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (`setting_key`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `translations` (
                `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                `lang` VARCHAR(8) NOT NULL,
                `trans_key` VARCHAR(150) NOT NULL,
                `trans_value` TEXT NOT NULL,
                `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uq_translations_lang_key` (`lang`, `trans_key`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `processed_updates` (
                `update_id` BIGINT NOT NULL,
                `chat_id` BIGINT NULL,
                `update_type` VARCHAR(40) NOT NULL DEFAULT 'unknown',
                `processed_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`update_id`),
                KEY `idx_processed_updates_at` (`processed_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $pdo->exec("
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $pdo->exec("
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        // Seed default bot settings safely without overwriting existing records
        $defaults = [
            ['maintenance_mode', '0', 'bool'],
            ['mandatory_sub_enabled', '0', 'bool'],
            ['welcome_image_enabled', '1', 'bool'],
            ['welcome_image_file_id', '', 'string'],
            ['welcome_screen_json', '{}', 'json'],
            ['dev_channel_json', json_encode([
                'enabled' => false,
                'url' => '',
                'username' => '',
                'labels' => [
                    'ar' => 'قناة التحديثات والتطوير',
                    'en' => 'Updates Channel',
                    'es' => 'Canal de Actualizaciones',
                    'zh' => '更新频道',
                    'ru' => 'Канал обновлений',
                ],
                'show_in_start' => true,
            ], JSON_UNESCAPED_UNICODE), 'json'],
            ['mandatory_sub_message_json', '{}', 'json'],
        ];
        $stmt = $pdo->prepare("INSERT IGNORE INTO `bot_settings` (`setting_key`, `setting_value`, `value_type`) VALUES (?, ?, ?)");
        foreach ($defaults as $row) {
            $stmt->execute($row);
        }
    },
];
