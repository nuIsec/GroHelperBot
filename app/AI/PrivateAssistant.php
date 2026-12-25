<?php

declare(strict_types=1);

namespace App\AI;

use App\Database\Database;
use App\Languages\Translator;
use App\Protection\ProtectionSettingsService;
use App\Security\Authorization;
use App\Security\CallbackGuard;
use App\Security\PromptInjectionGuard;
use App\Telegram\BotApi;
use App\Telegram\InlineKeyboard;

/**
 * Private AI Configuration Assistant.
 * Understands requests like "Disable images in my group" -> asks which group -> shows confirmation ->
 * ACTUALLY UPDATES the real database settings via ProtectionSettingsService and verifies persistence!
 */
final class PrivateAssistant
{
    private Database $db;
    private AIManager $ai;
    private ProtectionSettingsService $settingsService;
    private Authorization $auth;
    private CallbackGuard $callbacks;
    private BotApi $api;
    private Translator $translator;

    public function __construct(
        Database $db,
        AIManager $ai,
        ProtectionSettingsService $settingsService,
        Authorization $auth,
        CallbackGuard $callbacks,
        BotApi $api,
        Translator $translator
    ) {
        $this->db = $db;
        $this->ai = $ai;
        $this->settingsService = $settingsService;
        $this->auth = $auth;
        $this->callbacks = $callbacks;
        $this->api = $api;
        $this->translator = $translator;
    }

    public function handleText(int $userId, string $text, string $lang): bool
    {
        $groups = $this->auth->listManagedGroups($userId);
        if ($groups === []) {
            $this->api->sendMessage($userId, $this->translator->get('groups.none_managed', [], $lang));
            return true;
        }

        $parsed = $this->parseLocalConfigIntent($text);
        if ($parsed === null) {
            // Fall back to user's personal AI keys for nuanced phrasing
            $keys = $this->ai->listUserKeys($userId);
            if ($keys === []) {
                return false;
            }
            $allowedKeys = implode(', ', array_keys(ActionParser::ALLOWED_CONFIG_ACTIONS));
            $system = "Translate the admin's group configuration request into JSON ONLY. "
                . "Allowed setting_key values: {$allowedKeys}. "
                . "enable=true means block/turn on that protection; enable=false means allow/turn off. "
                . "Return {\"setting_key\":\"...\",\"enable\":true|false,\"label\":\"short description\"} or {\"setting_key\":null}.";
            $res = $this->ai->completeForOwner($userId, null, null, $system, PromptInjectionGuard::wrapUntrusted($text), true);
            if (!$res['ok']) {
                return false;
            }
            $parsed = ActionParser::parseConfigIntent($res['text']);
            if ($parsed['intent'] !== 'update_setting') {
                return false;
            }
        }

        // If user manages multiple groups, NEVER guess which group — present group picker!
        if (count($groups) === 1) {
            $g = $groups[0];
            $this->sendConfirmation($userId, (int) $g['chat_id'], (string) $g['title'], $parsed, $lang);
            return true;
        }

        $kb = InlineKeyboard::make();
        foreach (array_slice($groups, 0, 12) as $g) {
            $token = $this->callbacks->issue($userId, (int) $g['chat_id'], 'ai_cfg_pick', $parsed, 600, true);
            $kb->row(InlineKeyboard::callback('👥 ' . mb_substr((string) $g['title'], 0, 32), "tok:{$token}"));
        }
        $kb->row(InlineKeyboard::callback($this->translator->get('common.cancel', [], $lang), 'nav:main'));

        $this->api->sendMessage($userId, $this->translator->get('ai.pick_group_for_cfg', ['label' => Translator::esc($parsed['label'])], $lang), $kb->toArray());
        return true;
    }

    /** @param array<string, mixed> $parsed */
    public function sendConfirmation(int $userId, int $chatId, string $groupTitle, array $parsed, string $lang, ?int $editMessageId = null): void
    {
        $confirmToken = $this->callbacks->issue($userId, $chatId, 'ai_cfg_apply', $parsed, 600, true);
        $stateWord = ((int) $parsed['value'] === 1)
            ? $this->translator->get('common.enabled', [], $lang)
            : $this->translator->get('common.disabled', [], $lang);

        $text = $this->translator->get('ai.confirm_cfg_change', [
            'group' => Translator::esc($groupTitle),
            'setting' => Translator::esc((string) $parsed['label']),
            'state' => $stateWord,
        ], $lang);

        $kb = InlineKeyboard::make()
            ->row(
                InlineKeyboard::callback($this->translator->get('common.confirm', [], $lang), "tok:{$confirmToken}"),
                InlineKeyboard::callback($this->translator->get('common.cancel', [], $lang), 'nav:main')
            );

        if ($editMessageId !== null) {
            $this->api->editMessageText($userId, $editMessageId, $text, $kb->toArray());
        } else {
            $this->api->sendMessage($userId, $text, $kb->toArray());
        }
    }

    /**
     * ACTUALLY execute the database settings update after verifying authorization,
     * and verify the new value directly from MySQL before reporting success!
     *
     * @param array<string, mixed> $payload
     */
    public function applyConfirmedChange(int $userId, int $chatId, array $payload, string $lang, int $messageId): void
    {
        if (!$this->auth->canEditGroupSettings($chatId, $userId)) {
            $this->api->editMessageText($userId, $messageId, $this->translator->get('common.unauthorized', [], $lang));
            return;
        }

        $table = (string) ($payload['table'] ?? '');
        $column = (string) ($payload['column'] ?? '');
        $value = (int) ($payload['value'] ?? 0);

        try {
            $verified = match ($table) {
                'protection' => $this->settingsService->updateProtectionField($chatId, $column, $value),
                'media' => $this->settingsService->updateMediaField($chatId, $column, $value),
                'links' => $this->settingsService->updateLinkField($chatId, $column, $value),
                'captcha' => $this->settingsService->updateCaptchaField($chatId, $column, $value),
                default => false,
            };
        } catch (\Throwable $e) {
            $this->api->editMessageText($userId, $messageId, $this->translator->get('ai.cfg_update_failed', ['error' => Translator::esc($e->getMessage())], $lang));
            return;
        }

        if (!$verified) {
            $this->api->editMessageText($userId, $messageId, $this->translator->get('ai.cfg_update_failed', ['error' => 'Database verification mismatch'], $lang));
            return;
        }

        $stateWord = $value === 1
            ? $this->translator->get('common.enabled', [], $lang)
            : $this->translator->get('common.disabled', [], $lang);

        $kb = InlineKeyboard::make()
            ->row(InlineKeyboard::callback($this->translator->get('prot.title', [], $lang), "grp:{$chatId}:prot"))
            ->backRow($this->translator->get('common.main_menu', [], $lang), 'nav:main');

        $this->api->editMessageText(
            $userId,
            $messageId,
            $this->translator->get('ai.cfg_update_verified', [
                'setting' => Translator::esc((string) ($payload['label'] ?? $column)),
                'state' => $stateWord,
            ], $lang),
            $kb->toArray()
        );
    }

    /** @return array<string, mixed>|null */
    private function parseLocalConfigIntent(string $text): ?array
    {
        $t = mb_strtolower(trim($text));
        $isDisable = (bool) preg_match('/\b(allow|unblock|enable\s+sending|turn\s+off\s+protection|disable\s+protection)\b|(?:اسمح|افتح|الغاء\s+منع|إلغاء\s+منع|تعطيل\s+حماية|اطفئ|أطفئ|permitir|允许|разрешить)/iu', $t);
        $isBlock = (bool) preg_match('/\b(block|disable|prevent|ban|stop|forbid|no\s+one|turn\s+on|enable)\b|(?:امنع|اقفل|منع|ايقاف|إيقاف|لا\s+أحد|تفعيل|فعل|فعّل|bloquear|prohibir|禁止|запретить|включить)/iu', $t);

        if (!$isBlock && !$isDisable) {
            return null;
        }

        $rules = [
            ['/(?:photos?|images?|pictures?|صور|الصور|صورة|fotos?|im[aá]genes|图片|фото)/iu', 'media', 'block_photo', 'Photo Protection'],
            ['/(?:videos?|فيديو|الفيديوهات|مقاطع|v[ií]deos?|视频|видео)/iu', 'media', 'block_video', 'Video Protection'],
            ['/(?:stickers?|ملصق|ملصقات|pegatinas?|贴纸|стикер)/iu', 'media', 'block_sticker', 'Sticker Protection'],
            ['/(?:gifs?|animations?|متحرك|متحركة|动图|гиф)/iu', 'media', 'block_animation', 'GIF Protection'],
            ['/(?:links?|urls?|روابط|الروابط|enlaces?|链接|ссылк)/iu', 'protection', 'links_enabled', 'Link Protection'],
            ['/(?:captcha|verify|كابتشا|تحقق|التحقق|验证|капч)/iu', 'captcha', 'enabled', 'CAPTCHA Verification'],
            ['/(?:anti[\s-]?spam|سبام|السبام|反垃圾|спам)/iu', 'protection', 'antispam_enabled', 'Anti-Spam Protection'],
            ['/(?:anti[\s-]?flood|فلود|تكرار|防刷屏|флуд)/iu', 'protection', 'antiflood_enabled', 'Anti-Flood Protection'],
            ['/(?:anti[\s-]?raid|ريد|غارة|اقتحام|防突袭|рейд)/iu', 'protection', 'antiraid_enabled', 'Anti-Raid Protection'],
            ['/(?:profanity|swearing|bad\s+words|شتائم|سب|ألفاظ|الفاظ|脏话|мат)/iu', 'protection', 'profanity_enabled', 'Profanity Protection'],
            ['/(?:forwards?|forwarded|تحويل|اعادة\s+توجيه|إعادة\s+توجيه|reenv[ií]o|转发|пересыл)/iu', 'protection', 'block_forwards', 'Forward Protection'],
        ];

        foreach ($rules as [$regex, $table, $col, $label]) {
            if (preg_match($regex, $t) === 1) {
                $val = $isDisable ? 0 : 1;
                return [
                    'intent' => 'update_setting',
                    'setting_key' => "{$table}.{$col}",
                    'value' => $val,
                    'table' => $table,
                    'column' => $col,
                    'label' => $label,
                ];
            }
        }
        return null;
    }
}
