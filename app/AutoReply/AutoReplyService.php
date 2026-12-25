<?php

declare(strict_types=1);

namespace App\AutoReply;

use App\Core\RateLimiter;
use App\Database\Database;
use App\Languages\Translator;
use App\Protection\Profanity\TextNormalizer;
use App\Telegram\BotApi;
use App\Telegram\UpdateContext;

/**
 * Multilingual Automatic Reply Engine.
 * Matches incoming messages in the SAME detected language, selects randomly
 * from multiple responses, enforces cooldowns, and prevents bot-to-bot loops.
 */
final class AutoReplyService
{
    private Database $db;
    private RateLimiter $rateLimiter;
    private BotApi $api;

    public function __construct(Database $db, RateLimiter $rateLimiter, BotApi $api)
    {
        $this->db = $db;
        $this->rateLimiter = $rateLimiter;
        $this->api = $api;
    }

    public function handle(UpdateContext $ctx): bool
    {
        if ($ctx->isBotSender()) {
            return false;
        }
        $chatId = $ctx->getChatId();
        $msgId = $ctx->getMessageId();
        $text = $ctx->getText();
        if ($chatId === null || $msgId === null || $text === '') {
            return false;
        }

        $enabled = $this->db->scalar("SELECT `auto_replies_enabled` FROM `group_settings` WHERE `chat_id` = ?", [$chatId]);
        if ($enabled === false || (int) $enabled === 0) {
            return false;
        }

        $norm = TextNormalizer::normalize($text);
        if ($norm === '') {
            return false;
        }
        $detectedLang = $this->detectLanguage($text);

        $rules = $this->db->fetchAll("
            SELECT * FROM `auto_replies`
            WHERE `is_enabled` = 1
              AND (`chat_id` = ? OR `chat_id` IS NULL)
              AND (`language` = 'auto' OR `language` = ?)
            ORDER BY CASE WHEN `chat_id` IS NOT NULL THEN 0 ELSE 1 END ASC, `id` ASC
        ", [$chatId, $detectedLang]);

        foreach ($rules as $rule) {
            $trigger = (string) $rule['normalized_trigger'];
            $matched = match ((string) $rule['match_type']) {
                'exact' => $norm === $trigger,
                'starts_with' => str_starts_with($norm, $trigger),
                'regex' => @preg_match('~' . str_replace('~', '\~', (string) $rule['trigger_text']) . '~iu', $text) === 1,
                default => str_contains($norm, $trigger),
            };
            if (!$matched) {
                continue;
            }

            $cooldown = max(3, (int) ($rule['cooldown_seconds'] ?? 15));
            if (!$this->rateLimiter->allow("autoreply:{$chatId}:{$rule['id']}", 1, $cooldown)) {
                return false;
            }

            $responses = json_decode((string) $rule['responses_json'], true);
            if (!is_array($responses) || $responses === []) {
                continue;
            }
            $chosen = (string) $responses[random_int(0, count($responses) - 1)];
            $firstName = Translator::esc((string) ($ctx->from()['first_name'] ?? ''));
            $rendered = str_replace('{first_name}', $firstName, $chosen);

            $this->api->sendMessage($chatId, $rendered, null, 'HTML', $msgId);
            return true;
        }

        return false;
    }

    /** @param string[] $responses */
    public function addRule(?int $chatId, string $trigger, array $responses, string $language = 'auto', string $matchType = 'contains', ?int $addedBy = null, int $cooldown = 15): bool
    {
        $cleanTrigger = trim($trigger);
        $cleanResponses = array_values(array_filter(array_map('trim', $responses), static fn(string $r): bool => $r !== ''));
        if ($cleanTrigger === '' || $cleanResponses === []) {
            return false;
        }
        $norm = TextNormalizer::normalize($cleanTrigger);
        return $this->db->execute("
            INSERT INTO `auto_replies` (`chat_id`, `trigger_text`, `normalized_trigger`, `match_type`, `language`, `responses_json`, `cooldown_seconds`, `is_enabled`, `added_by`)
            VALUES (?, ?, ?, ?, ?, ?, ?, 1, ?)
        ", [$chatId, mb_substr($cleanTrigger, 0, 255), mb_substr($norm, 0, 255), $matchType, $language, json_encode($cleanResponses, JSON_UNESCAPED_UNICODE), $cooldown, $addedBy]) > 0;
    }

    public function deleteRule(int $ruleId, ?int $chatId): bool
    {
        if ($chatId === null) {
            return $this->db->execute("DELETE FROM `auto_replies` WHERE `id` = ? AND `chat_id` IS NULL", [$ruleId]) > 0;
        }
        return $this->db->execute("DELETE FROM `auto_replies` WHERE `id` = ? AND `chat_id` = ?", [$ruleId, $chatId]) > 0;
    }

    public function listRules(?int $chatId): array
    {
        if ($chatId === null) {
            return $this->db->fetchAll("SELECT * FROM `auto_replies` WHERE `chat_id` IS NULL ORDER BY `id` DESC LIMIT 40");
        }
        return $this->db->fetchAll("SELECT * FROM `auto_replies` WHERE `chat_id` = ? ORDER BY `id` DESC LIMIT 40", [$chatId]);
    }

    public function exportJson(?int $chatId): string
    {
        $rows = $this->listRules($chatId);
        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'trigger' => $row['trigger_text'],
                'match_type' => $row['match_type'],
                'language' => $row['language'],
                'responses' => json_decode((string) $row['responses_json'], true) ?? [],
                'cooldown_seconds' => (int) $row['cooldown_seconds'],
            ];
        }
        return json_encode($out, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) ?: '[]';
    }

    public function detectLanguage(string $text): string
    {
        if (preg_match('/\p{Arabic}/u', $text) === 1) {
            return 'ar';
        }
        if (preg_match('/\p{Han}/u', $text) === 1) {
            return 'zh';
        }
        if (preg_match('/\p{Cyrillic}/u', $text) === 1) {
            return 'ru';
        }
        if (preg_match('/\b(?:hola|buenos|gracias|adi[oó]s)\b/iu', $text) === 1) {
            return 'es';
        }
        return 'en';
    }
}
