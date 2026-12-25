<?php

declare(strict_types=1);

namespace App\Languages;

use App\Database\Database;

/**
 * Strictly persistent language resolver.
 * Never overwrites a user's saved language using Telegram client language_code,
 * incoming message text, group language, or AI response language.
 */
final class LanguageResolver
{
    private Database $db;
    private Translator $translator;

    public function __construct(Database $db, Translator $translator)
    {
        $this->db = $db;
        $this->translator = $translator;
    }

    public function forUser(int $userId): string
    {
        $lang = $this->db->scalar(
            "SELECT `language` FROM `users` WHERE `telegram_id` = ?",
            [$userId]
        );
        if (is_string($lang) && $lang !== '') {
            return $this->translator->normalize($lang);
        }
        return Translator::DEFAULT_LANG;
    }

    public function forGroup(int $chatId): string
    {
        $lang = $this->db->scalar(
            "SELECT `language` FROM `groups` WHERE `chat_id` = ?",
            [$chatId]
        );
        if (is_string($lang) && $lang !== '') {
            return $this->translator->normalize($lang);
        }
        return Translator::DEFAULT_LANG;
    }

    public function setUserLanguage(int $userId, string $lang): string
    {
        $code = $this->translator->normalize($lang);
        $this->db->execute(
            "UPDATE `users` SET `language` = ?, `language_explicit` = 1 WHERE `telegram_id` = ?",
            [$code, $userId]
        );
        return $code;
    }

    public function setGroupLanguage(int $chatId, string $lang): string
    {
        $code = $this->translator->normalize($lang);
        $this->db->execute(
            "UPDATE `groups` SET `language` = ? WHERE `chat_id` = ?",
            [$code, $chatId]
        );
        return $code;
    }

    /**
     * Resolve AI response language independently from UI language.
     */
    public function forGroupAi(int $chatId, ?string $preferredLang = null): string
    {
        if ($preferredLang !== null && in_array(strtolower($preferredLang), Translator::SUPPORTED, true)) {
            return strtolower($preferredLang);
        }
        $aiLang = $this->db->scalar(
            "SELECT `response_language` FROM `ai_settings` WHERE `chat_id` = ?",
            [$chatId]
        );
        if (is_string($aiLang) && in_array(strtolower($aiLang), Translator::SUPPORTED, true)) {
            return strtolower($aiLang);
        }
        return $this->forGroup($chatId);
    }
}
