<?php

declare(strict_types=1);

return [
    'name' => '005_create_welcome_and_autoreply_tables',
    'up' => static function (\PDO $pdo): void {
        $pdo->exec("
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `goodbye_settings` (
                `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                `chat_id` BIGINT NOT NULL,
                `enabled` TINYINT(1) NOT NULL DEFAULT 0,
                `templates_json` JSON NULL,
                `delete_after_seconds` SMALLINT UNSIGNED NOT NULL DEFAULT 0,
                `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uq_goodbye_settings_chat_id` (`chat_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `welcome_events_dedup` (
                `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                `chat_id` BIGINT NOT NULL,
                `user_id` BIGINT NOT NULL,
                `event_type` ENUM('join','leave') NOT NULL,
                `bucket_minute` INT UNSIGNED NOT NULL,
                `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uq_welcome_event_dedup` (`chat_id`, `user_id`, `event_type`, `bucket_minute`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $pdo->exec("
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `rate_limits` (
                `rate_key` VARCHAR(160) NOT NULL,
                `hits` INT UNSIGNED NOT NULL DEFAULT 1,
                `window_start` INT UNSIGNED NOT NULL,
                `expires_at` INT UNSIGNED NOT NULL,
                PRIMARY KEY (`rate_key`),
                KEY `idx_rate_limits_exp` (`expires_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        // Seed starter multilingual auto-replies (global defaults, chat_id NULL) only if empty
        $count = (int) $pdo->query("SELECT COUNT(*) FROM `auto_replies` WHERE `chat_id` IS NULL")->fetchColumn();
        if ($count === 0) {
            $stmt = $pdo->prepare("
                INSERT INTO `auto_replies` (`chat_id`, `trigger_text`, `normalized_trigger`, `match_type`, `language`, `responses_json`, `cooldown_seconds`, `is_enabled`)
                VALUES (NULL, ?, ?, 'exact', ?, ?, 20, 1)
            ");
            $seeds = [
                ['اهلا', 'اهلا', 'ar', ['نورت يا قلبي ❤️', 'يا أهلاً وسهلاً بك {first_name}!', 'أهلاً بك، نتمنى لك وقتاً ممتعاً معنا 😊']],
                ['السلام عليكم', 'السلام عليكم', 'ar', ['وعليكم السلام ورحمة الله وبركاته 🌹', 'وعليكم السلام أهلاً بك يا {first_name} ❤️']],
                ['hello', 'hello', 'en', ['Hey {first_name}! Welcome! 😊', 'Hello! Glad to see you here ❤️', 'Hi there! How is your day going?']],
                ['hi', 'hi', 'en', ['Hi {first_name}! Always welcome here ❤️', 'Hey! Nice to have you with us 😊']],
                ['hola', 'hola', 'es', ['¡Hola {first_name}! Bienvenido ❤️', '¡Hola! Qué gusto verte por aquí 😊']],
                ['你好', '你好', 'zh', ['你好，{first_name}！欢迎你来到这里 😊', '你好！很高兴见到你 ❤️']],
                ['привет', 'привет', 'ru', ['Привет, {first_name}! Добро пожаловать ❤️', 'Привет! Рады видеть тебя здесь 😊']],
            ];
            foreach ($seeds as $s) {
                $stmt->execute([$s[0], $s[1], $s[2], json_encode($s[3], JSON_UNESCAPED_UNICODE)]);
            }
        }
    },
];
