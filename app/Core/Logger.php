<?php

declare(strict_types=1);

namespace App\Core;

final class Logger
{
    private const LEVELS = [
        'debug' => 10,
        'info' => 20,
        'warning' => 30,
        'error' => 40,
        'critical' => 50,
    ];

    private string $logDir;
    private int $threshold;

    public function __construct(string $logDir, string $level = 'warning')
    {
        $this->logDir = rtrim($logDir, DIRECTORY_SEPARATOR);
        $this->threshold = self::LEVELS[strtolower($level)] ?? 30;
        if (!is_dir($this->logDir)) {
            @mkdir($this->logDir, 0750, true);
        }
    }

    /** @param array<string, mixed> $context */
    public function debug(string $message, array $context = []): void
    {
        $this->write('debug', $message, $context);
    }

    /** @param array<string, mixed> $context */
    public function info(string $message, array $context = []): void
    {
        $this->write('info', $message, $context);
    }

    /** @param array<string, mixed> $context */
    public function warning(string $message, array $context = []): void
    {
        $this->write('warning', $message, $context);
    }

    /** @param array<string, mixed> $context */
    public function error(string $message, array $context = []): void
    {
        $this->write('error', $message, $context);
    }

    /** @param array<string, mixed> $context */
    public function critical(string $message, array $context = []): void
    {
        $this->write('critical', $message, $context);
    }

    /** @param array<string, mixed> $context */
    private function write(string $level, string $message, array $context): void
    {
        if ((self::LEVELS[$level] ?? 30) < $this->threshold) {
            return;
        }

        $safeMessage = SecretMasker::mask($message);
        $safeContext = SecretMasker::maskContext($context);
        $entry = [
            'ts' => gmdate('c'),
            'level' => strtoupper($level),
            'msg' => $safeMessage,
        ];
        if ($safeContext !== []) {
            $entry['ctx'] = $safeContext;
        }

        $line = json_encode($entry, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL;
        $file = $this->logDir . DIRECTORY_SEPARATOR . 'bot-' . gmdate('Y-m-d') . '.log';
        @file_put_contents($file, $line, FILE_APPEND | LOCK_EX);
    }

    /** @return string[] Latest lines (secret-masked) for admin panel log viewer */
    public function tail(int $limit = 30): array
    {
        $files = glob($this->logDir . DIRECTORY_SEPARATOR . 'bot-*.log') ?: [];
        rsort($files);
        if ($files === []) {
            return [];
        }
        $lines = @file($files[0], FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
        $slice = array_slice($lines, -$limit);
        return array_map(static fn(string $l): string => SecretMasker::mask($l), $slice);
    }
}
