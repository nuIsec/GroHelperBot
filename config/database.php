<?php

declare(strict_types=1);

return [
    'driver' => 'mysql',
    'host' => (string) ($_ENV['DB_HOST'] ?? 'localhost'),
    'port' => (int) ($_ENV['DB_PORT'] ?? 3306),
    'database' => (string) ($_ENV['DB_DATABASE'] ?? ''),
    'username' => (string) ($_ENV['DB_USERNAME'] ?? ''),
    'password' => (string) ($_ENV['DB_PASSWORD'] ?? ''),
    'charset' => (string) ($_ENV['DB_CHARSET'] ?? 'utf8mb4'),
    'collation' => 'utf8mb4_unicode_ci',
    'options' => [
        \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
        \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
        \PDO::ATTR_EMULATE_PREPARES => false,
        \PDO::ATTR_STRINGIFY_FETCHES => false,
        \PDO::ATTR_TIMEOUT => 5,
    ],
];
