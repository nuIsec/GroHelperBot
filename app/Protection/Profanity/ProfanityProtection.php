<?php

declare(strict_types=1);

namespace App\Protection\Profanity;

use App\Database\Database;
use App\Telegram\UpdateContext;

/**
 * Profanity & Obfuscated Offensive Language Protection.
 * Reads fresh DB state first; if profanity_enabled == 0, NEVER triggers any action.
 */
final class ProfanityProtection
{
    private Database $db;

    public function __construct(Database $db)
    {
        $this->db = $db;
    }

    /**
     * @param array<string, mixed> $settings Fresh protection_settings row
     * @return array{triggered: bool, rule: string, action: string, mute_seconds: int, max_warnings: int, reason: string}|null
     */
    public function evaluate(UpdateContext $ctx, array $settings): ?array
    {
        // Strict guard: disabled module NEVER moderates
        if (empty($settings['profanity_enabled'])) {
            return null;
        }

        $text = $ctx->getText();
        $chatId = $ctx->getChatId();
        if ($text === '' || $chatId === null) {
            return null;
        }

        $foldTa = !empty($settings['profanity_fold_ta_marbuta']);
        $strict = !empty($settings['profanity_strict_obfuscation']);
        $arabizi = !empty($settings['profanity_arabizi_enabled']);
        $candidates = TextNormalizer::candidates($text, $foldTa, $arabizi);

        // Fetch allowed-word exemptions (global + group-specific)
        $allowedRows = $this->db->fetchAll(
            "SELECT `normalized_word` FROM `allowed_words` WHERE `chat_id` IS NULL OR `chat_id` = ?",
            [$chatId]
        );
        $allowedSet = [];
        foreach ($allowedRows as $row) {
            $w = trim((string) $row['normalized_word']);
            if ($w !== '') {
                $allowedSet[] = $w;
            }
        }

        // Remove explicitly allowlisted phrases from candidates before checking
        foreach ($allowedSet as $safeWord) {
            foreach ($candidates as $key => $val) {
                if ($val !== '') {
                    $candidates[$key] = str_replace($safeWord, ' ', $val);
                }
            }
        }

        // Fetch banned expressions (global + group-specific)
        $bannedRows = $this->db->fetchAll(
            "SELECT `word`, `normalized_word`, `is_regex`, `severity`, `action` FROM `banned_words` WHERE `chat_id` IS NULL OR `chat_id` = ?",
            [$chatId]
        );

        foreach ($bannedRows as $row) {
            $isRegex = !empty($row['is_regex']);
            $rawWord = (string) $row['word'];
            $normWord = (string) $row['normalized_word'];
            if ($normWord === '') {
                $normWord = TextNormalizer::normalize($rawWord, $foldTa);
            }
            if ($normWord === '' && !$isRegex) {
                continue;
            }

            $matched = false;
            if ($isRegex) {
                $pattern = '~' . str_replace('~', '\~', $rawWord) . '~iu';
                $matched = @preg_match($pattern, $candidates['standard']) === 1
                    || ($strict && @preg_match($pattern, $candidates['compact']) === 1);
            } else {
                // Token-boundary safe match on standard form first
                $quoted = preg_quote($normWord, '/');
                $boundaryPattern = '/(?<![\p{L}\p{N}])' . $quoted . '(?![\p{L}\p{N}])/u';
                if (preg_match($boundaryPattern, $candidates['standard']) === 1) {
                    $matched = true;
                } elseif ($strict) {
                    $normDedup = (string) preg_replace('/(\p{L})\1{1,}/u', '$1', (string) preg_replace('/[^\p{L}\p{N}]/u', '', $normWord));
                    $qDedup = preg_quote($normDedup, '/');
                    $dedupBoundary = '/(?<![\p{L}\p{N}])' . $qDedup . '(?![\p{L}\p{N}])/u';
                    if (
                        preg_match($boundaryPattern, $candidates['stripped']) === 1 ||
                        preg_match($boundaryPattern, $candidates['compact']) === 1 ||
                        ($normDedup !== '' && preg_match($dedupBoundary, $candidates['dedup']) === 1) ||
                        ($arabizi && $candidates['arabizi'] !== '' && $normDedup !== '' && preg_match($dedupBoundary, $candidates['arabizi']) === 1)
                    ) {
                        $matched = true;
                    }
                }
            }

            if ($matched) {
                $moduleAction = (string) ($settings['profanity_action'] ?? 'warn');
                if ($moduleAction === 'log_only') {
                    return [
                        'triggered' => true,
                        'rule' => 'profanity',
                        'action' => 'log_only',
                        'mute_seconds' => 0,
                        'max_warnings' => (int) ($settings['profanity_max_warnings'] ?? 3),
                        'reason' => 'profanity_match',
                    ];
                }
                return [
                    'triggered' => true,
                    'rule' => 'profanity',
                    'action' => $moduleAction,
                    'mute_seconds' => (int) ($settings['profanity_mute_seconds'] ?? 3600),
                    'max_warnings' => (int) ($settings['profanity_max_warnings'] ?? 3),
                    'reason' => 'profanity_match',
                ];
            }
        }

        return null;
    }

    public function addWord(?int $chatId, string $word, bool $isRegex = false, string $language = 'all', string $severity = 'medium', string $action = 'warn', ?int $addedBy = null, string $listName = 'default'): bool
    {
        $clean = trim($word);
        if ($clean === '') {
            return false;
        }
        if ($isRegex && @preg_match('~' . str_replace('~', '\~', $clean) . '~iu', '') === false) {
            return false;
        }
        $norm = $isRegex ? $clean : TextNormalizer::normalize($clean, false);
        return $this->db->execute("
            INSERT INTO `banned_words` (`chat_id`, `list_name`, `word`, `normalized_word`, `language`, `is_regex`, `severity`, `action`, `added_by`)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
        ", [$chatId, $listName, mb_substr($clean, 0, 255), mb_substr($norm, 0, 255), $language, $isRegex ? 1 : 0, $severity, $action, $addedBy]) > 0;
    }

    public function removeWord(int $id, ?int $chatId): bool
    {
        if ($chatId === null) {
            return $this->db->execute("DELETE FROM `banned_words` WHERE `id` = ? AND `chat_id` IS NULL", [$id]) > 0;
        }
        return $this->db->execute("DELETE FROM `banned_words` WHERE `id` = ? AND `chat_id` = ?", [$id, $chatId]) > 0;
    }

    public function addAllowedWord(?int $chatId, string $word, ?int $addedBy = null): bool
    {
        $norm = TextNormalizer::normalize(trim($word), false);
        if ($norm === '') {
            return false;
        }
        return $this->db->execute("
            INSERT INTO `allowed_words` (`chat_id`, `word`, `normalized_word`, `added_by`)
            VALUES (?, ?, ?, ?)
        ", [$chatId, mb_substr(trim($word), 0, 255), mb_substr($norm, 0, 255), $addedBy]) > 0;
    }
}
