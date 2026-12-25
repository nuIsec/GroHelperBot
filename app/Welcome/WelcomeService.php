<?php

declare(strict_types=1);

namespace App\Welcome;

use App\Database\Database;
use App\Languages\LanguageResolver;
use App\Languages\Translator;
use App\Telegram\BotApi;
use App\Telegram\InlineKeyboard;

/**
 * Welcome & Goodbye system with multiple randomized variations per language,
 * placeholder rendering, media/sticker support, inline buttons, auto-cleanup,
 * and atomic minute-bucket deduplication to prevent duplicate greetings.
 */
final class WelcomeService
{
    private Database $db;
    private BotApi $api;
    private Translator $translator;
    private LanguageResolver $langResolver;

    public function __construct(Database $db, BotApi $api, Translator $translator, LanguageResolver $langResolver)
    {
        $this->db = $db;
        $this->api = $api;
        $this->translator = $translator;
        $this->langResolver = $langResolver;
    }

    public function sendWelcome(int $chatId, int $userId, string $firstName, string $groupTitle): bool
    {
        if (!$this->acquireEventLock($chatId, $userId, 'join')) {
            return false;
        }
        $cfg = $this->db->fetchOne("SELECT * FROM `welcome_settings` WHERE `chat_id` = ?", [$chatId]);
        $gsEnabled = $this->db->scalar("SELECT `welcome_enabled` FROM `group_settings` WHERE `chat_id` = ?", [$chatId]);
        if ($cfg === null || empty($cfg['enabled']) || ($gsEnabled !== false && (int) $gsEnabled === 0)) {
            return false;
        }

        $lang = $this->langResolver->forGroup($chatId);
        $templates = json_decode((string) ($cfg['templates_json'] ?? '{}'), true);
        $pool = (is_array($templates) && !empty($templates[$lang]) && is_array($templates[$lang]))
            ? $templates[$lang]
            : $this->defaultWelcomeTemplates($lang);
        $template = (string) $pool[random_int(0, count($pool) - 1)];

        $memberCount = (int) ($this->db->scalar("SELECT `member_count` FROM `groups` WHERE `chat_id` = ?", [$chatId]) ?: 0);
        $rendered = $this->render($template, $userId, $firstName, $groupTitle, $memberCount);

        $kb = null;
        $buttons = json_decode((string) ($cfg['buttons_json'] ?? '[]'), true);
        if (is_array($buttons) && $buttons !== []) {
            $builder = InlineKeyboard::make();
            foreach ($buttons as $btn) {
                if (is_array($btn) && !empty($btn['label']) && !empty($btn['url'])) {
                    try {
                        $builder->row(InlineKeyboard::url((string) $btn['label'], (string) $btn['url']));
                    } catch (\InvalidArgumentException) {
                        continue;
                    }
                }
            }
            $arr = $builder->toArray();
            if ($arr['inline_keyboard'] !== []) {
                $kb = $arr;
            }
        }

        $mediaType = (string) ($cfg['media_type'] ?? 'none');
        $mediaId = (string) ($cfg['media_file_id'] ?? '');
        $res = match (true) {
            $mediaType === 'photo' && $mediaId !== '' => $this->api->sendPhoto($chatId, $mediaId, $rendered, $kb),
            $mediaType === 'animation' && $mediaId !== '' => $this->api->sendAnimation($chatId, $mediaId, $rendered, $kb),
            $mediaType === 'video' && $mediaId !== '' => $this->api->sendVideo($chatId, $mediaId, $rendered, $kb),
            default => $this->api->sendMessage($chatId, $rendered, $kb),
        };

        if ($mediaType === 'sticker' && $mediaId !== '') {
            $this->api->sendSticker($chatId, $mediaId);
        }

        $deleteAfter = (int) ($cfg['delete_after_seconds'] ?? 0);
        if ($deleteAfter > 0 && $res['ok'] && isset($res['result']['message_id'])) {
            $this->scheduleDelete($chatId, (int) $res['result']['message_id'], $deleteAfter);
        }

        return (bool) $res['ok'];
    }

    public function sendGoodbye(int $chatId, int $userId, string $firstName, string $groupTitle): bool
    {
        if (!$this->acquireEventLock($chatId, $userId, 'leave')) {
            return false;
        }
        $cfg = $this->db->fetchOne("SELECT * FROM `goodbye_settings` WHERE `chat_id` = ?", [$chatId]);
        $gsEnabled = $this->db->scalar("SELECT `goodbye_enabled` FROM `group_settings` WHERE `chat_id` = ?", [$chatId]);
        if ($cfg === null || empty($cfg['enabled']) || ($gsEnabled !== false && (int) $gsEnabled === 0)) {
            return false;
        }

        $lang = $this->langResolver->forGroup($chatId);
        $templates = json_decode((string) ($cfg['templates_json'] ?? '{}'), true);
        $pool = (is_array($templates) && !empty($templates[$lang]) && is_array($templates[$lang]))
            ? $templates[$lang]
            : $this->defaultGoodbyeTemplates($lang);
        $template = (string) $pool[random_int(0, count($pool) - 1)];

        $memberCount = (int) ($this->db->scalar("SELECT `member_count` FROM `groups` WHERE `chat_id` = ?", [$chatId]) ?: 0);
        $rendered = $this->render($template, $userId, $firstName, $groupTitle, $memberCount);
        $res = $this->api->sendMessage($chatId, $rendered);

        $deleteAfter = (int) ($cfg['delete_after_seconds'] ?? 0);
        if ($deleteAfter > 0 && $res['ok'] && isset($res['result']['message_id'])) {
            $this->scheduleDelete($chatId, (int) $res['result']['message_id'], $deleteAfter);
        }

        return (bool) $res['ok'];
    }

    private function acquireEventLock(int $chatId, int $userId, string $eventType): bool
    {
        $bucket = (int) floor(time() / 60);
        $affected = $this->db->execute("
            INSERT IGNORE INTO `welcome_events_dedup` (`chat_id`, `user_id`, `event_type`, `bucket_minute`)
            VALUES (?, ?, ?, ?)
        ", [$chatId, $userId, $eventType, $bucket]);
        return $affected === 1;
    }

    private function render(string $template, int $userId, string $firstName, string $groupTitle, int $memberCount): string
    {
        $safeName = Translator::esc($firstName !== '' ? $firstName : (string) $userId);
        $mention = '<a href="tg://user?id=' . $userId . '">' . $safeName . '</a>';
        return strtr($template, [
            '{first_name}' => $safeName,
            '{mention}' => $mention,
            '{user}' => $mention,
            '{group_name}' => Translator::esc($groupTitle),
            '{member_count}' => (string) $memberCount,
        ]);
    }

    private function scheduleDelete(int $chatId, int $messageId, int $delaySeconds): void
    {
        $runAt = gmdate('Y-m-d H:i:s', time() + max(5, $delaySeconds));
        $this->db->execute("
            INSERT INTO `scheduled_tasks` (`task_type`, `chat_id`, `payload_json`, `run_at`, `status`)
            VALUES ('delete_message', ?, ?, ?, 'pending')
        ", [$chatId, json_encode(['message_id' => $messageId]), $runAt]);
    }

    /** @return string[] */
    private function defaultWelcomeTemplates(string $lang): array
    {
        return match ($lang) {
            'ar' => [
                "🎉 أهلاً وسهلاً بك يا {first_name} ❤️\nنورت {group_name}، نتمنى لك وقتاً ممتعاً معنا!",
                "🌹 حياك الله يا {mention} في {group_name}!\nأنت العضو رقم {member_count}.",
            ],
            'es' => [
                "🎉 ¡Bienvenido, {first_name}! ❤️\nNos alegra tenerte en {group_name}.",
                "👋 ¡Hola {mention}! Disfruta tu estancia en {group_name}.",
            ],
            'zh' => [
                "🎉 欢迎你，{first_name}！❤️\n很高兴你加入 {group_name}！",
                "👋 欢迎 {mention} 来到 {group_name}，祝你在这里度过愉快的时光！",
            ],
            'ru' => [
                "🎉 Добро пожаловать, {first_name}! ❤️\nМы рады видеть тебя в {group_name}!",
                "👋 Привет, {mention}! Приятного общения в {group_name}.",
            ],
            default => [
                "🎉 Welcome, {first_name}! ❤️\nWe're happy to have you in {group_name}. Enjoy your stay!",
                "👋 Hey {mention}! Welcome to {group_name}. Member #{member_count}.",
            ],
        };
    }

    /** @return string[] */
    private function defaultGoodbyeTemplates(string $lang): array
    {
        return match ($lang) {
            'ar' => ["👋 مع السلامة يا {first_name}، نتمنى نشوفك تاني!"],
            'es' => ["👋 ¡Adiós, {first_name}! Esperamos verte pronto."],
            'zh' => ["👋 再见，{first_name}！期待再次见到你。"],
            'ru' => ["👋 До свидания, {first_name}! Надеемся увидеть тебя снова."],
            default => ["👋 Goodbye, {first_name}! Hope to see you again!"],
        };
    }
}
