<?php

declare(strict_types=1);

return [
    'name' => '004_create_automation_and_logs_tables',
    'up' => static function (\PDO $pdo): void {
        $pdo->exec("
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $pdo->exec("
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $pdo->exec("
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $pdo->exec("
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $pdo->exec("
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $pdo->exec("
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $pdo->exec("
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $pdo->exec("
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $pdo->exec("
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $pdo->exec("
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $pdo->exec("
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");
    },
];
