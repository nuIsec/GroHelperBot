<?php

declare(strict_types=1);

namespace App\Core;

final class SecretMasker
{
    /** @var string[] */
    private static array $knownSecrets = [];

    public static function register(string $secret): void
    {
        $trimmed = trim($secret);
        if (strlen($trimmed) >= 8) {
            self::$knownSecrets[$trimmed] = true;
        }
    }

    public static function mask(string $text): string
    {
        if ($text === '') {
            return '';
        }

        // Replace explicitly registered runtime secrets first
        foreach (array_keys(self::$knownSecrets) as $secret) {
            $text = str_replace($secret, '[REDACTED]', $text);
        }

        // Redact Telegram bot tokens in URLs or strings (digits:30+ chars)
        $text = (string) preg_replace('/\b\d{7,12}:[A-Za-z0-9_-]{25,}\b/', '[BOT_TOKEN_REDACTED]', $text);
        // Redact common AI API key formats (Google AIza, OpenAI/Groq sk-/gsk_, OpenRouter sk-or-)
        $text = (string) preg_replace('/\b(AIza[0-9A-Za-z\-_]{20,}|sk-or-[0-9A-Za-z\-_]{16,}|gsk_[0-9A-Za-z\-_]{16,}|sk-[0-9A-Za-z\-_]{20,})\b/', '[API_KEY_REDACTED]', $text);
        // Redact Bearer tokens
        $text = (string) preg_replace('/(Bearer\s+)[A-Za-z0-9\-\._~\+\/]+=*/i', '$1[REDACTED]', $text);

        return $text;
    }

    /**
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    public static function maskContext(array $context): array
    {
        $sensitiveKeys = ['token', 'bot_token', 'api_key', 'secret', 'webhook_secret', 'password', 'authorization', 'encrypted_key', 'app_key'];
        $clean = [];
        foreach ($context as $k => $v) {
            $lower = strtolower((string) $k);
            if (in_array($lower, $sensitiveKeys, true) || str_contains($lower, 'secret') || str_contains($lower, 'api_key') || str_contains($lower, 'token')) {
                $clean[$k] = '[REDACTED]';
                continue;
            }
            if (is_array($v)) {
                $clean[$k] = self::maskContext($v);
            } elseif (is_string($v)) {
                $clean[$k] = self::mask($v);
            } else {
                $clean[$k] = $v;
            }
        }
        return $clean;
    }
}
