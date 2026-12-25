<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

$basePath = __DIR__;
$autoload = $basePath . '/vendor/autoload.php';
if (is_file($autoload)) {
    require $autoload;
} else {
    spl_autoload_register(static function (string $class) use ($basePath): void {
        if (str_starts_with($class, 'App\\')) {
            $path = $basePath . '/app/' . str_replace('\\', '/', substr($class, 4)) . '.php';
            if (is_file($path)) {
                require $path;
            }
        }
    });
}

use App\Core\Env;
use App\Database\Database;
use App\Database\Migrator;

Env::load($basePath);
$missing = Env::validateRequired(['DB_HOST', 'DB_DATABASE', 'DB_USERNAME']);
if ($missing !== []) {
    fwrite(STDERR, "[ERROR] Missing required environment variables: " . implode(', ', $missing) . PHP_EOL);
    exit(1);
}

try {
    $dbConfig = require $basePath . '/config/database.php';
    $db = new Database($dbConfig);
    $migrator = new Migrator($db, $basePath . '/database/migrations');

    echo "Running Al-Haris PHP Telegram Bot migrations...\n";
    $result = $migrator->migrate();

    foreach ($result['applied'] as $name) {
        echo "  [APPLIED] {$name}\n";
    }
    foreach ($result['skipped'] as $name) {
        echo "  [SKIPPED] {$name} (already applied)\n";
    }

    echo "\nDone! Applied: " . count($result['applied']) . ", Skipped: " . count($result['skipped']) . "\n";
    exit(0);
} catch (\Throwable $e) {
    fwrite(STDERR, "[MIGRATION FAILED] " . $e->getMessage() . PHP_EOL);
    exit(1);
}
