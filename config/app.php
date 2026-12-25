<?php

declare(strict_types=1);

return [
    'env' => $_ENV['APP_ENV'] ?? 'production',
    'debug' => filter_var($_ENV['APP_DEBUG'] ?? false, FILTER_VALIDATE_BOOL),
    'url' => rtrim((string) ($_ENV['APP_URL'] ?? 'https://example.com'), '/'),
    'key' => (string) ($_ENV['APP_KEY'] ?? ''),
    'timezone' => (string) ($_ENV['TIMEZONE'] ?? 'Africa/Cairo'),
    'log_level' => (string) ($_ENV['LOG_LEVEL'] ?? 'warning'),
    'default_language' => 'ar',
    'supported_languages' => ['ar', 'en', 'es', 'zh', 'ru'],
    'language_labels' => [
        'ar' => 'العربية',
        'en' => 'English',
        'es' => 'Español',
        'zh' => '简体中文',
        'ru' => 'Русский',
    ],
    'bot_token' => (string) ($_ENV['BOT_TOKEN'] ?? ''),
    'bot_username' => ltrim((string) ($_ENV['BOT_USERNAME'] ?? ''), '@'),
    'super_admin_ids' => array_values(array_filter(array_map(
        static fn(string $id): int => (int) trim($id),
        explode(',', (string) ($_ENV['SUPER_ADMIN_IDS'] ?? ''))
    ))),
    'webhook_url' => (string) ($_ENV['WEBHOOK_URL'] ?? ''),
    'webhook_secret' => (string) ($_ENV['WEBHOOK_SECRET'] ?? ''),
    'webhook_max_connections' => max(1, min(100, (int) ($_ENV['WEBHOOK_MAX_CONNECTIONS'] ?? 40))),
    'webhook_drop_pending' => filter_var($_ENV['WEBHOOK_DROP_PENDING_UPDATES'] ?? false, FILTER_VALIDATE_BOOL),
    'allowed_updates' => [
        'message',
        'edited_message',
        'callback_query',
        'chat_member',
        'my_chat_member',
        'chat_join_request',
    ],
    'worker_batch_size' => max(1, (int) ($_ENV['WORKER_BATCH_SIZE'] ?? 25)),
    'broadcast_global_rate_per_sec' => max(1, min(28, (int) ($_ENV['BROADCAST_GLOBAL_RATE_PER_SEC'] ?? 24))),
    'broadcast_per_chat_delay_ms' => max(20, (int) ($_ENV['BROADCAST_PER_CHAT_DELAY_MS'] ?? 50)),
    'webhook_retention_days' => max(1, (int) ($_ENV['WEBHOOK_RETENTION_DAYS'] ?? 7)),
    'message_log_retention_days' => max(1, (int) ($_ENV['MESSAGE_LOG_RETENTION_DAYS'] ?? 30)),
    'default_welcome_image_path' => (string) ($_ENV['DEFAULT_WELCOME_IMAGE_PATH'] ?? ''),
];
