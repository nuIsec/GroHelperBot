<?php

declare(strict_types=1);

namespace App\Admin;

use App\AI\AIManager;
use App\AI\ContextManager;
use App\AutoReply\AutoReplyService;
use App\Database\Database;
use App\Languages\Translator;
use App\Logging\StatsService;
use App\Protection\ProtectionSettingsService;
use App\Telegram\InlineKeyboard;

/**
 * Group-specific Telegram-native configuration panels.
 * Every protection category opens its OWN focused menu — never dumped into one screen.
 * Every toggle writes to MySQL via ProtectionSettingsService and re-reads fresh state.
 */
final class GroupPanel
{
    private Database $db;
    private ProtectionSettingsService $settings;
    private ContextManager $aiContext;
    private AIManager $ai;
    private StatsService $stats;
    private AutoReplyService $autoReplies;
    private Translator $translator;

    public function __construct(
        Database $db,
        ProtectionSettingsService $settings,
        ContextManager $aiContext,
        AIManager $ai,
        StatsService $stats,
        AutoReplyService $autoReplies,
        Translator $translator
    ) {
        $this->db = $db;
        $this->settings = $settings;
        $this->aiContext = $aiContext;
        $this->ai = $ai;
        $this->stats = $stats;
        $this->autoReplies = $autoReplies;
        $this->translator = $translator;
    }

    /** @return array{text: string, markup: array<string, mixed>} */
    public function groupOverview(int $chatId, string $lang): array
    {
        $this->settings->ensureGroupRows($chatId);
        $g = $this->db->fetchOne("SELECT * FROM `groups` WHERE `chat_id` = ?", [$chatId]);
        $title = Translator::esc((string) ($g['title'] ?? $chatId));
        $gLang = (string) ($g['language'] ?? 'ar');
        $st = $this->stats->groupStats($chatId);

        $text = $this->translator->get('groups.overview', [
            'title' => $title,
            'lang' => strtoupper($gLang),
            'deleted' => $st['messages_deleted'],
            'warns' => $st['total_warnings'],
            'mutes' => $st['total_mutes'],
            'ai' => $st['ai_decisions'],
        ], $lang);

        $kb = InlineKeyboard::make()
            ->row(
                InlineKeyboard::callback($this->translator->get('prot.title', [], $lang), "grp:{$chatId}:prot"),
                InlineKeyboard::callback($this->translator->get('ai.panel_title', [], $lang), "grp:{$chatId}:ai")
            )
            ->row(
                InlineKeyboard::callback($this->translator->get('welcome.title', [], $lang), "grp:{$chatId}:welcome"),
                InlineKeyboard::callback($this->translator->get('ar.title', [], $lang), "grp:{$chatId}:ar")
            )
            ->row(
                InlineKeyboard::callback($this->translator->get('groups.btn_lang', [], $lang), "grp:{$chatId}:lang"),
                InlineKeyboard::callback($this->translator->get('groups.btn_stats', [], $lang), "grp:{$chatId}:stats")
            )
            ->backRow($this->translator->get('common.back', [], $lang), 'nav:groups');

        return ['text' => $text, 'markup' => $kb->toArray()];
    }

    /** @return array{text: string, markup: array<string, mixed>} */
    public function protectionHub(int $chatId, string $lang): array
    {
        $p = $this->settings->getProtection($chatId);
        $cap = $this->settings->getCaptcha($chatId);
        $flag = static fn(mixed $v): string => !empty($v) ? '✅' : '⛔';

        $text = $this->translator->get('prot.hub_text', [], $lang);
        $kb = InlineKeyboard::make()
            ->row(
                InlineKeyboard::callback($flag($cap['enabled'] ?? 0) . ' ' . $this->translator->get('prot.captcha', [], $lang), "grp:{$chatId}:p:captcha"),
                InlineKeyboard::callback($flag($p['antispam_enabled'] ?? 0) . ' ' . $this->translator->get('prot.antispam', [], $lang), "grp:{$chatId}:p:antispam")
            )
            ->row(
                InlineKeyboard::callback($flag($p['antiflood_enabled'] ?? 0) . ' ' . $this->translator->get('prot.antiflood', [], $lang), "grp:{$chatId}:p:antiflood"),
                InlineKeyboard::callback($flag($p['antiraid_enabled'] ?? 0) . ' ' . $this->translator->get('prot.antiraid', [], $lang), "grp:{$chatId}:p:antiraid")
            )
            ->row(
                InlineKeyboard::callback($flag($p['links_enabled'] ?? 0) . ' ' . $this->translator->get('prot.links', [], $lang), "grp:{$chatId}:p:links"),
                InlineKeyboard::callback($flag($p['media_enabled'] ?? 0) . ' ' . $this->translator->get('prot.media', [], $lang), "grp:{$chatId}:p:media")
            )
            ->row(
                InlineKeyboard::callback($flag($p['profanity_enabled'] ?? 0) . ' ' . $this->translator->get('prot.profanity', [], $lang), "grp:{$chatId}:p:profanity"),
                InlineKeyboard::callback($flag($p['account_enabled'] ?? 0) . ' ' . $this->translator->get('prot.account', [], $lang), "grp:{$chatId}:p:account")
            )
            ->row(
                InlineKeyboard::callback($flag($p['permissions_enabled'] ?? 0) . ' ' . $this->translator->get('prot.permissions', [], $lang), "grp:{$chatId}:p:permissions"),
                InlineKeyboard::callback($flag($p['advanced_enabled'] ?? 0) . ' ' . $this->translator->get('prot.advanced', [], $lang), "grp:{$chatId}:p:advanced")
            )
            ->backRow($this->translator->get('common.back', [], $lang), "grp:{$chatId}:open");

        return ['text' => $text, 'markup' => $kb->toArray()];
    }

    /** @return array{text: string, markup: array<string, mixed>} */
    public function mediaMenu(int $chatId, string $lang): array
    {
        $p = $this->settings->getProtection($chatId);
        $m = $this->settings->getMedia($chatId);
        $flag = static fn(mixed $v): string => !empty($v) ? '✅' : '⛔';

        $text = $this->translator->get('prot.media_desc', ['master' => $flag($p['media_enabled'] ?? 0)], $lang);
        $kb = InlineKeyboard::make()
            ->row(InlineKeyboard::callback(
                $flag($p['media_enabled'] ?? 0) . ' ' . $this->translator->get('prot.master_switch', [], $lang),
                "ptog:{$chatId}:p:media_enabled:media"
            ))
            ->row(
                InlineKeyboard::callback($flag($m['block_photo'] ?? 0) . ' ' . $this->translator->get('media.photo', [], $lang), "ptog:{$chatId}:m:block_photo:media"),
                InlineKeyboard::callback($flag($m['block_video'] ?? 0) . ' ' . $this->translator->get('media.video', [], $lang), "ptog:{$chatId}:m:block_video:media")
            )
            ->row(
                InlineKeyboard::callback($flag($m['block_animation'] ?? 0) . ' ' . $this->translator->get('media.animation', [], $lang), "ptog:{$chatId}:m:block_animation:media"),
                InlineKeyboard::callback($flag($m['block_sticker'] ?? 0) . ' ' . $this->translator->get('media.sticker', [], $lang), "ptog:{$chatId}:m:block_sticker:media")
            )
            ->row(
                InlineKeyboard::callback($flag($m['block_document'] ?? 0) . ' ' . $this->translator->get('media.document', [], $lang), "ptog:{$chatId}:m:block_document:media"),
                InlineKeyboard::callback($flag($m['block_audio'] ?? 0) . ' ' . $this->translator->get('media.audio', [], $lang), "ptog:{$chatId}:m:block_audio:media")
            )
            ->row(
                InlineKeyboard::callback($flag($m['block_voice'] ?? 0) . ' ' . $this->translator->get('media.voice', [], $lang), "ptog:{$chatId}:m:block_voice:media"),
                InlineKeyboard::callback($flag($m['block_video_note'] ?? 0) . ' ' . $this->translator->get('media.video_note', [], $lang), "ptog:{$chatId}:m:block_video_note:media")
            )
            ->row(
                InlineKeyboard::callback($flag($m['block_contact'] ?? 0) . ' ' . $this->translator->get('media.contact', [], $lang), "ptog:{$chatId}:m:block_contact:media"),
                InlineKeyboard::callback($flag($m['block_location'] ?? 0) . ' ' . $this->translator->get('media.location', [], $lang), "ptog:{$chatId}:m:block_location:media")
            )
            ->row(InlineKeyboard::callback($flag($m['block_poll'] ?? 0) . ' ' . $this->translator->get('media.poll', [], $lang), "ptog:{$chatId}:m:block_poll:media"))
            ->backRow($this->translator->get('common.back', [], $lang), "grp:{$chatId}:prot");

        return ['text' => $text, 'markup' => $kb->toArray()];
    }

    /** @return array{text: string, markup: array<string, mixed>} */
    public function linksMenu(int $chatId, string $lang): array
    {
        $p = $this->settings->getProtection($chatId);
        $l = $this->settings->getLinks($chatId);
        $flag = static fn(mixed $v): string => !empty($v) ? '✅' : '⛔';

        $text = $this->translator->get('prot.links_desc', ['master' => $flag($p['links_enabled'] ?? 0)], $lang);
        $kb = InlineKeyboard::make()
            ->row(InlineKeyboard::callback(
                $flag($p['links_enabled'] ?? 0) . ' ' . $this->translator->get('prot.master_switch', [], $lang),
                "ptog:{$chatId}:p:links_enabled:links"
            ))
            ->row(
                InlineKeyboard::callback($flag($l['block_external_urls'] ?? 0) . ' ' . $this->translator->get('links.external', [], $lang), "ptog:{$chatId}:l:block_external_urls:links"),
                InlineKeyboard::callback($flag($l['block_tg_invites'] ?? 0) . ' ' . $this->translator->get('links.tg_invite', [], $lang), "ptog:{$chatId}:l:block_tg_invites:links")
            )
            ->row(
                InlineKeyboard::callback($flag($l['block_tg_channels'] ?? 0) . ' ' . $this->translator->get('links.tg_channel', [], $lang), "ptog:{$chatId}:l:block_tg_channels:links"),
                InlineKeyboard::callback($flag($l['block_tg_groups'] ?? 0) . ' ' . $this->translator->get('links.tg_group', [], $lang), "ptog:{$chatId}:l:block_tg_groups:links")
            )
            ->row(
                InlineKeyboard::callback($flag($l['block_shorteners'] ?? 0) . ' ' . $this->translator->get('links.shortener', [], $lang), "ptog:{$chatId}:l:block_shorteners:links"),
                InlineKeyboard::callback($flag($l['block_suspicious_redirects'] ?? 0) . ' ' . $this->translator->get('links.redirect', [], $lang), "ptog:{$chatId}:l:block_suspicious_redirects:links")
            )
            ->backRow($this->translator->get('common.back', [], $lang), "grp:{$chatId}:prot");

        return ['text' => $text, 'markup' => $kb->toArray()];
    }

    /** @return array{text: string, markup: array<string, mixed>} */
    public function captchaMenu(int $chatId, string $lang): array
    {
        $c = $this->settings->getCaptcha($chatId);
        $flag = static fn(mixed $v): string => !empty($v) ? '✅' : '⛔';
        $mode = (string) ($c['mode'] ?? 'math');

        $text = $this->translator->get('prot.captcha_desc', [
            'state' => $flag($c['enabled'] ?? 0),
            'mode' => $mode,
            'timeout' => (int) ($c['timeout_seconds'] ?? 120),
            'attempts' => (int) ($c['max_attempts'] ?? 3),
        ], $lang);

        $modes = ['math', 'digits', 'text', 'button', 'multiple_choice', 'custom_question'];
        $kb = InlineKeyboard::make()
            ->row(InlineKeyboard::callback(
                $flag($c['enabled'] ?? 0) . ' ' . $this->translator->get('prot.master_switch', [], $lang),
                "ptog:{$chatId}:c:enabled:captcha"
            ));

        $row = [];
        foreach ($modes as $m) {
            $mark = $m === $mode ? '• ' : '';
            $row[] = InlineKeyboard::callback($mark . $this->translator->get("cap_mode.{$m}", [], $lang), "capmode:{$chatId}:{$m}");
            if (count($row) === 2) {
                $kb->row(...$row);
                $row = [];
            }
        }
        if ($row !== []) {
            $kb->row(...$row);
        }

        $kb->row(
            InlineKeyboard::callback($flag($c['restrict_until_verified'] ?? 1) . ' ' . $this->translator->get('captcha.restrict_opt', [], $lang), "ptog:{$chatId}:c:restrict_until_verified:captcha"),
            InlineKeyboard::callback($flag($c['exempt_trusted'] ?? 1) . ' ' . $this->translator->get('captcha.exempt_opt', [], $lang), "ptog:{$chatId}:c:exempt_trusted:captcha")
        );
        $kb->backRow($this->translator->get('common.back', [], $lang), "grp:{$chatId}:prot");
        return ['text' => $text, 'markup' => $kb->toArray()];
    }

    /** @return array{text: string, markup: array<string, mixed>} */
    public function simpleModuleMenu(int $chatId, string $module, string $lang): array
    {
        $p = $this->settings->getProtection($chatId);
        $flag = static fn(mixed $v): string => !empty($v) ? '✅' : '⛔';
        $kb = InlineKeyboard::make();

        $masterCol = match ($module) {
            'antispam' => 'antispam_enabled',
            'antiflood' => 'antiflood_enabled',
            'antiraid' => 'antiraid_enabled',
            'profanity' => 'profanity_enabled',
            'account' => 'account_enabled',
            'permissions' => 'permissions_enabled',
            default => 'advanced_enabled',
        };
        $kb->row(InlineKeyboard::callback(
            $flag($p[$masterCol] ?? 0) . ' ' . $this->translator->get('prot.master_switch', [], $lang),
            "ptog:{$chatId}:p:{$masterCol}:{$module}"
        ));

        $subToggles = match ($module) {
            'antispam' => ['antispam_duplicates', 'antispam_ads', 'antispam_forwards'],
            'antiflood' => ['antiflood_repeat_chars_enabled', 'antiflood_emoji_enabled'],
            'antiraid' => ['antiraid_escalate_captcha'],
            'profanity' => ['profanity_strict_obfuscation', 'profanity_fold_ta_marbuta', 'profanity_arabizi_enabled'],
            'account' => ['account_block_no_username', 'account_block_bots', 'account_block_suspicious_name'],
            'permissions' => ['new_member_block_links', 'new_member_block_media', 'new_member_block_forwards'],
            default => ['block_forwards', 'block_channel_forwards', 'block_mentions_enabled', 'block_polls', 'cleanup_service_messages', 'custom_keywords_enabled'],
        };

        $row = [];
        foreach ($subToggles as $col) {
            $row[] = InlineKeyboard::callback(
                $flag($p[$col] ?? 0) . ' ' . $this->translator->get("pf.{$col}", [], $lang),
                "ptog:{$chatId}:p:{$col}:{$module}"
            );
            if (count($row) === 2) {
                $kb->row(...$row);
                $row = [];
            }
        }
        if ($row !== []) {
            $kb->row(...$row);
        }

        if ($module === 'profanity') {
            $kb->row(
                InlineKeyboard::callback($this->translator->get('prof.btn_add_word', [], $lang), "grp_act:{$chatId}:banword_add"),
                InlineKeyboard::callback($this->translator->get('prof.btn_add_allow', [], $lang), "grp_act:{$chatId}:allowword_add")
            );
        }

        $kb->backRow($this->translator->get('common.back', [], $lang), "grp:{$chatId}:prot");
        return ['text' => $this->translator->get("prot.{$module}", [], $lang) . "\n\n" . $this->translator->get('prot.toggle_hint', [], $lang), 'markup' => $kb->toArray()];
    }

    /** @return array{text: string, markup: array<string, mixed>} */
    public function aiMenu(int $chatId, int $userId, string $lang): array
    {
        $cfg = $this->aiContext->getGroupAiSettings($chatId);
        $inter = $this->aiContext->getInteractionSettings($chatId);
        $flag = static fn(mixed $v): string => !empty($v) ? '✅' : '⛔';
        $mode = (string) ($cfg['mode'] ?? 'hybrid');
        $provider = (string) ($cfg['provider_code'] ?? 'gemini');

        $text = $this->translator->get('ai.group_panel_text', [
            'state' => $flag($cfg['enabled'] ?? 0),
            'mode' => $mode,
            'provider' => strtoupper($provider),
            'social' => $flag($inter['enabled'] ?? 0),
        ], $lang);

        $kb = InlineKeyboard::make()
            ->row(
                InlineKeyboard::callback($flag($cfg['enabled'] ?? 0) . ' ' . $this->translator->get('ai.btn_toggle', [], $lang), "aitog:{$chatId}:enabled"),
                InlineKeyboard::callback($flag($inter['enabled'] ?? 0) . ' ' . $this->translator->get('ai.btn_social', [], $lang), "aitog:{$chatId}:social")
            )
            ->row(
                InlineKeyboard::callback(($mode === 'autonomous' ? '✅ ' : '▫️ ') . 'Auto', "aimode:{$chatId}:autonomous"),
                InlineKeyboard::callback(($mode === 'admin_only' ? '✅ ' : '▫️ ') . 'Admin', "aimode:{$chatId}:admin_only")
            )
            ->row(
                InlineKeyboard::callback(($mode === 'selected_mods' ? '✅ ' : '▫️ ') . 'Mods', "aimode:{$chatId}:selected_mods"),
                InlineKeyboard::callback(($mode === 'hybrid' ? '✅ ' : '▫️ ') . 'Hybrid', "aimode:{$chatId}:hybrid")
            )
            ->row(
                InlineKeyboard::callback(($provider === 'gemini' ? '✅ ' : '▫️ ') . 'Gemini', "aiprov:{$chatId}:gemini"),
                InlineKeyboard::callback(($provider === 'groq' ? '✅ ' : '▫️ ') . 'Groq', "aiprov:{$chatId}:groq"),
                InlineKeyboard::callback(($provider === 'openrouter' ? '✅ ' : '▫️ ') . 'OpenRouter', "aiprov:{$chatId}:openrouter")
            )
            ->row(
                InlineKeyboard::callback($flag($cfg['delete_target_message'] ?? 1) . ' ' . $this->translator->get('ai.btn_del_target', [], $lang), "aitog:{$chatId}:delete_target_message"),
                InlineKeyboard::callback($flag($cfg['delete_mod_command'] ?? 1) . ' ' . $this->translator->get('ai.btn_del_cmd', [], $lang), "aitog:{$chatId}:delete_mod_command")
            )
            ->row(InlineKeyboard::callback($this->translator->get('ai.btn_assign_my_keys', [], $lang), "aiassign:{$chatId}:{$userId}"))
            ->backRow($this->translator->get('common.back', [], $lang), "grp:{$chatId}:open");

        return ['text' => $text, 'markup' => $kb->toArray()];
    }

    /** @return array{text: string, markup: array<string, mixed>} */
    public function welcomeMenu(int $chatId, string $lang): array
    {
        $w = $this->db->fetchOne("SELECT * FROM `welcome_settings` WHERE `chat_id` = ?", [$chatId]);
        $g = $this->db->fetchOne("SELECT * FROM `goodbye_settings` WHERE `chat_id` = ?", [$chatId]);
        $flag = static fn(mixed $v): string => !empty($v) ? '✅' : '⛔';

        $text = $this->translator->get('welcome.menu_text', [
            'w' => $flag($w['enabled'] ?? 1),
            'g' => $flag($g['enabled'] ?? 0),
        ], $lang);

        $kb = InlineKeyboard::make()
            ->row(
                InlineKeyboard::callback($flag($w['enabled'] ?? 1) . ' ' . $this->translator->get('welcome.btn_toggle_w', [], $lang), "grptog:{$chatId}:welcome"),
                InlineKeyboard::callback($flag($g['enabled'] ?? 0) . ' ' . $this->translator->get('welcome.btn_toggle_g', [], $lang), "grptog:{$chatId}:goodbye")
            )
            ->row(
                InlineKeyboard::callback($this->translator->get('welcome.btn_edit_w', [], $lang), "grp_act:{$chatId}:welcome_text"),
                InlineKeyboard::callback($this->translator->get('welcome.btn_edit_g', [], $lang), "grp_act:{$chatId}:goodbye_text")
            )
            ->backRow($this->translator->get('common.back', [], $lang), "grp:{$chatId}:open");

        return ['text' => $text, 'markup' => $kb->toArray()];
    }

    /** @return array{text: string, markup: array<string, mixed>} */
    public function autoReplyMenu(int $chatId, string $lang): array
    {
        $enabled = (int) ($this->db->scalar("SELECT `auto_replies_enabled` FROM `group_settings` WHERE `chat_id` = ?", [$chatId]) ?: 0);
        $rules = $this->autoReplies->listRules($chatId);
        $flag = $enabled === 1 ? '✅' : '⛔';

        $lines = [$this->translator->get('ar.menu_text', ['state' => $flag], $lang), ''];
        $kb = InlineKeyboard::make()
            ->row(
                InlineKeyboard::callback("{$flag} " . $this->translator->get('prot.master_switch', [], $lang), "grptog:{$chatId}:autoreply"),
                InlineKeyboard::callback($this->translator->get('admin.btn_ar_add', [], $lang), "grp_act:{$chatId}:ar_add")
            );
        foreach (array_slice($rules, 0, 8) as $r) {
            $id = (int) $r['id'];
            $t = Translator::esc(mb_substr((string) $r['trigger_text'], 0, 22));
            $lines[] = "• [{$r['language']}] <b>{$t}</b>";
            $kb->row(InlineKeyboard::callback("🗑️ {$t}", "grpar_del:{$chatId}:{$id}"));
        }
        $kb->backRow($this->translator->get('common.back', [], $lang), "grp:{$chatId}:open");
        return ['text' => implode("\n", $lines), 'markup' => $kb->toArray()];
    }

    /** @return array{text: string, markup: array<string, mixed>} */
    public function groupLangMenu(int $chatId, string $lang): array
    {
        $cur = (string) ($this->db->scalar("SELECT `language` FROM `groups` WHERE `chat_id` = ?", [$chatId]) ?: 'ar');
        $labels = ['ar' => 'العربية', 'en' => 'English', 'es' => 'Español', 'zh' => '简体中文', 'ru' => 'Русский'];
        $kb = InlineKeyboard::make();
        foreach ($labels as $code => $label) {
            $mark = $code === $cur ? '• ' : '';
            $kb->row(InlineKeyboard::callback($mark . $label, "grplang:{$chatId}:{$code}"));
        }
        $kb->backRow($this->translator->get('common.back', [], $lang), "grp:{$chatId}:open");
        return ['text' => $this->translator->get('groups.pick_lang', [], $lang), 'markup' => $kb->toArray()];
    }
}
