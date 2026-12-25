<?php

declare(strict_types=1);

namespace App\Core;

final class Env
{
    public static function load(string $basePath): void
    {
        $envFile = $basePath . DIRECTORY_SEPARATOR . '.env';
        if (!is_file($envFile) || !is_readable($envFile)) {
            return;
        }

        if (class_exists(\Dotenv\Dotenv::class)) {
            try {
                $dotenv = \Dotenv\Dotenv::createImmutable($basePath);
                $dotenv->safeLoad();
                return;
            } catch (\Dotenv\Exception\InvalidFileException $e) {
                if (PHP_SAPI === 'cli') {
                    fwrite(
                        STDERR,
                        "[WARN] .env contains syntax incompatible with strict phpdotenv parsing (" .
                        $e->getMessage() .
                        "). Falling back to safe parser; wrap values with spaces in double quotes (e.g. OPENROUTER_APP_TITLE=\"Al-Haris Telegram Bot\")." .
                        PHP_EOL
                    );
                }
                self::loadFallback($envFile);
                return;
            }
        }

        self::loadFallback($envFile);
    }

    private static function loadFallback(string $envFile): void
    {
        $lines = file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            if (str_starts_with($line, 'export ')) {
                $line = trim(substr($line, 7));
            }
            $pos = strpos($line, '=');
            if ($pos === false) {
                continue;
            }
            $key = trim(substr($line, 0, $pos));
            $val = trim(substr($line, $pos + 1));
            if (
                (str_starts_with($val, '"') && str_ends_with($val, '"') && strlen($val) >= 2) ||
                (str_starts_with($val, "'") && str_ends_with($val, "'") && strlen($val) >= 2)
            ) {
                $val = substr($val, 1, -1);
            } else {
                // Strip unquoted inline comment preceded by whitespace
                $val = (string) preg_replace('/\s+#.*$/', '', $val);
                $val = trim($val);
            }
            if ($key !== '' && !array_key_exists($key, $_ENV)) {
                $_ENV[$key] = $val;
                $_SERVER[$key] = $val;
                putenv("{$key}={$val}");
            }
        }
    }

    /**
     * @param string[] $requiredKeys
     * @return string[] Missing key names
     */
    public static function validateRequired(array $requiredKeys): array
    {
        $missing = [];
        foreach ($requiredKeys as $key) {
            $val = $_ENV[$key] ?? getenv($key);
            if ($val === false || trim((string) $val) === '') {
                $missing[] = $key;
            }
        }
        return $missing;
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        $val = $_ENV[$key] ?? getenv($key);
        return ($val === false || $val === '') ? $default : $val;
    }
}
