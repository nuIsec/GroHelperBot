<?php

declare(strict_types=1);

namespace App\Admin;

use App\AutoReply\AutoReplyService;
use App\Core\Logger;
use App\Database\Database;
use App\Languages\Translator;
use App\Logging\AuditLogger;
use App\Logging\StatsService;
use App\Services\BotSettingsService;
use App\Services\BroadcastService;
use App\Telegram\BotApi;
use App\Telegram\InlineKeyboard;

/**
 * Comprehensive Telegram-native Admin Panel (~30 real, DB-backed features).
 * Every caller MUST be authorized via Authorization::isBotAdmin() before invoking render/mutation methods.
 */
final class AdminPanel
{
    private Database $db;
    private BotApi $api;
    private Translator $translator;
    private StatsService $stats;
    private BotSettingsService $botSettings;
    private BroadcastService $broadcasts;
    private AutoReplyService $autoReplies;
    private AuditLogger $audit;
    private Logger $logger;

    public function __construct(
        Database $db,
        BotApi $api,
        Translator $translator,
        StatsService $stats,
        BotSettingsService $botSettings,
        BroadcastService $broadcasts,
        AutoReplyService $autoReplies,
        AuditLogger $audit,
        Logger $logger
    ) {
        $this->db = $db;
        $this->api = $api;
        $this->translator = $translator;
        $this->stats = $stats;
        $this->botSettings = $botSettings;
        $this->broadcasts = $broadcasts;
        $this->autoReplies = $autoReplies;
        $this->audit = $audit;
        $this->logger = $logger;
    }

    /** @return array{text: string, markup: array<string, mixed>} */
    public function mainMenu(string $lang): array
    {
        $s = $this->stats->globalStats();
        $maintOn = $this->botSettings->isMaintenance();
        $msubOn = (bool) $this->botSettings->get('mandatory_sub_enabled', false);
        $maint = $maintOn ? '🟡' : '🟢';
        $msub = $msubOn ? '✅' : '⛔';

        $text = $this->translator->get('admin.dashboard_header', [
            'users' => $s['total_users'],
            'active' => $s['active_users'],
            'banned' => $s['banned_users'],
            'groups' => $s['total_groups'],
            'channels' => $s['total_channels'],
            'ai' => $s['ai_decisions'],
            'maint' => $maint,
            'msub' => $msub,
        ], $lang);

        $kb = InlineKeyboard::make()
            // Section 1: Insights & Members
            ->row(
                InlineKeyboard::callback($this->translator->get('admin.btn_stats', [], $lang), 'adm:stats'),
                InlineKeyboard::callback($this->translator->get('admin.btn_users', [], $lang), 'adm:users:1')
            )
            // Section 2: Growth & Messaging
            ->row(
                InlineKeyboard::callback($this->translator->get('admin.btn_msub', [], $lang), 'adm:msub'),
                InlineKeyboard::callback($this->translator->get('admin.btn_broadcast', [], $lang), 'adm:bc')
            )
            // Section 3: Branding & Channels
            ->row(
                InlineKeyboard::callback($this->translator->get('admin.btn_welcome', [], $lang), 'adm:welcome'),
                InlineKeyboard::callback($this->translator->get('admin.btn_devch', [], $lang), 'adm:devch')
            )
            // Section 4: Automation & Team
            ->row(
                InlineKeyboard::callback($this->translator->get('admin.btn_autoreply', [], $lang), 'adm:autoreply'),
                InlineKeyboard::callback($this->translator->get('admin.btn_admins', [], $lang), 'adm:admins')
            )
            // Section 5: Monitoring Logs
            ->row(
                InlineKeyboard::callback($this->translator->get('admin.btn_logs', [], $lang), 'adm:logs'),
                InlineKeyboard::callback($this->translator->get('admin.btn_errors', [], $lang), 'adm:errors')
            )
            // Section 6: System Controls
            ->row(
                InlineKeyboard::callback($this->translator->get('admin.btn_settings', [], $lang), 'adm:settings'),
                InlineKeyboard::callback(($maintOn ? '✅ ' : '⛔ ') . $this->translator->get('admin.btn_maint', [], $lang), 'adm:toggle:maint')
            )
            ->backRow($this->translator->get('common.main_menu', [], $lang), 'nav:main');

        return ['text' => $text, 'markup' => $kb->toArray()];
    }

    /** @return array{text: string, markup: array<string, mixed>} */
    public function statsScreen(string $lang): array
    {
        $s = $this->stats->globalStats();
        $text = $this->translator->get('admin.stats_full', $s, $lang);
        $kb = InlineKeyboard::make()
            ->row(InlineKeyboard::callback($this->translator->get('common.refresh', [], $lang), 'adm:stats'))
            ->backRow($this->translator->get('common.back', [], $lang), 'adm:menu');
        return ['text' => $text, 'markup' => $kb->toArray()];
    }

    /** @return array{text: string, markup: array<string, mixed>} */
    public function usersScreen(string $lang, int $page = 1): array
    {
        $perPage = 8;
        $total = (int) $this->db->scalar("SELECT COUNT(*) FROM `users`");
        $totalPages = max(1, (int) ceil($total / $perPage));
        $page = max(1, min($totalPages, $page));
        $offset = ($page - 1) * $perPage;

        $rows = $this->db->fetchAll(
            "SELECT `telegram_id`, `first_name`, `username`, `language`, `is_banned`, `is_active` FROM `users` ORDER BY `id` DESC LIMIT ? OFFSET ?",
            [$perPage, $offset]
        );

        $lines = [$this->translator->get('admin.users_title', ['total' => $total], $lang), ''];
        $kb = InlineKeyboard::make();
        foreach ($rows as $u) {
            $uid = (int) $u['telegram_id'];
            $status = !empty($u['is_banned']) ? '🚫' : (!empty($u['is_active']) ? '🟢' : '⚪');
            $name = Translator::esc(mb_substr((string) ($u['first_name'] ?: $uid), 0, 22));
            $uname = !empty($u['username']) ? ' @' . Translator::esc((string) $u['username']) : '';
            $lines[] = "{$status} <b>{$name}</b>{$uname} — <code>{$uid}</code> [{$u['language']}]";
            $kb->row(InlineKeyboard::callback("{$status} {$name}", "adm:user:{$uid}"));
        }

        $kb->row(InlineKeyboard::callback($this->translator->get('admin.btn_lookup_user', [], $lang), 'adm:user_lookup'));
        $kb->paginationRow($page, $totalPages, 'adm:users');
        $kb->backRow($this->translator->get('common.back', [], $lang), 'adm:menu');

        return ['text' => implode("\n", $lines), 'markup' => $kb->toArray()];
    }

    /** @return array{text: string, markup: array<string, mixed>} */
    public function userDetailScreen(int $targetId, string $lang): array
    {
        $u = $this->db->fetchOne("SELECT * FROM `users` WHERE `telegram_id` = ?", [$targetId]);
        if ($u === null) {
            return [
                'text' => $this->translator->get('common.not_found', [], $lang),
                'markup' => InlineKeyboard::make()->backRow($this->translator->get('common.back', [], $lang), 'adm:users:1')->toArray(),
            ];
        }
        $warns = (int) $this->db->scalar("SELECT COUNT(*) FROM `user_warnings` WHERE `user_id` = ? AND `is_active` = 1", [$targetId]);
        $mutes = (int) $this->db->scalar("SELECT COUNT(*) FROM `moderation_actions` WHERE `target_user_id` = ? AND `action` = 'mute'", [$targetId]);
        $banned = !empty($u['is_banned']);

        $text = $this->translator->get('admin.user_detail', [
            'id' => $targetId,
            'name' => Translator::esc((string) ($u['first_name'] ?? '')),
            'username' => !empty($u['username']) ? '@' . Translator::esc((string) $u['username']) : '—',
            'lang' => (string) $u['language'],
            'status' => $banned ? $this->translator->get('common.banned', [], $lang) : $this->translator->get('common.active', [], $lang),
            'warns' => $warns,
            'mutes' => $mutes,
        ], $lang);

        $kb = InlineKeyboard::make()
            ->row(InlineKeyboard::callback(
                $banned ? $this->translator->get('admin.btn_unban_user', [], $lang) : $this->translator->get('admin.btn_ban_user', [], $lang),
                "adm:user_toggle_ban:{$targetId}"
            ))
            ->backRow($this->translator->get('common.back', [], $lang), 'adm:users:1');
        return ['text' => $text, 'markup' => $kb->toArray()];
    }

    /** @return array{text: string, markup: array<string, mixed>} */
    public function mandatorySubScreen(string $lang): array
    {
        $enabled = (bool) $this->botSettings->get('mandatory_sub_enabled', false);
        $sources = $this->db->fetchAll("SELECT * FROM `mandatory_subscriptions` ORDER BY `sort_order` ASC, `id` ASC");

        $lines = [
            $this->translator->get('admin.msub_title', ['state' => $enabled ? '✅' : '⛔'], $lang),
            $this->translator->get('admin.msub_admin_note', [], $lang),
            '',
        ];
        $kb = InlineKeyboard::make()
            ->row(InlineKeyboard::callback(
                ($enabled ? '✅ ' : '⛔ ') . $this->translator->get('admin.btn_msub_gate', [], $lang),
                'adm:toggle:msub'
            ))
            ->row(
                InlineKeyboard::callback($this->translator->get('admin.btn_msub_add_ch', [], $lang), 'adm:msub_add:channel'),
                InlineKeyboard::callback($this->translator->get('admin.btn_msub_add_grp', [], $lang), 'adm:msub_add:group')
            )
            ->row(
                InlineKeyboard::callback($this->translator->get('admin.btn_msub_add_web', [], $lang), 'adm:msub_add:website'),
                InlineKeyboard::callback($this->translator->get('admin.btn_msub_msg', [], $lang), 'adm:msub_msg')
            );

        foreach ($sources as $src) {
            $id = (int) $src['id'];
            $icon = $src['source_type'] === 'website' ? '🌐' : ($src['source_type'] === 'group' ? '👥' : '📢');
            $badge = !empty($src['is_active']) ? '✅' : '⚠️';
            $title = mb_substr((string) ($src['title'] ?: $src['username'] ?: $src['invite_url']), 0, 24);
            $lines[] = "{$badge} {$icon} <b>" . Translator::esc($title) . "</b>";
            $kb->row(
                InlineKeyboard::callback("🔍 {$title}", "adm:msub_check:{$id}"),
                InlineKeyboard::callback('🗑️', "adm:msub_del:{$id}")
            );
        }

        if ($sources === []) {
            $lines[] = $this->translator->get('admin.msub_empty', [], $lang);
        }

        $kb->backRow($this->translator->get('common.back', [], $lang), 'adm:menu');
        return ['text' => implode("\n", $lines), 'markup' => $kb->toArray()];
    }

    /** @return array{text: string, markup: array<string, mixed>} */
    public function broadcastScreen(string $lang): array
    {
        $latest = $this->broadcasts->latest(5);
        $lines = [$this->translator->get('admin.bc_title', [], $lang), ''];
        $kb = InlineKeyboard::make()
            ->row(
                InlineKeyboard::callback($this->translator->get('admin.btn_bc_users', [], $lang), 'adm:bc_new:all_users'),
                InlineKeyboard::callback($this->translator->get('admin.btn_bc_groups', [], $lang), 'adm:bc_new:groups')
            )
            ->row(
                InlineKeyboard::callback($this->translator->get('admin.btn_bc_channels', [], $lang), 'adm:bc_new:channels'),
                InlineKeyboard::callback($this->translator->get('admin.btn_bc_selected', [], $lang), 'adm:bc_new:selected_users')
            );

        foreach ($latest as $bc) {
            $id = (int) $bc['id'];
            $lines[] = "#{$id} [{$bc['status']}] {$bc['target_type']} — {$bc['sent_count']}/{$bc['total_count']} (✗{$bc['failed_count']})";
            if (in_array((string) $bc['status'], ['running', 'scheduled'], true)) {
                $kb->row(InlineKeyboard::callback("⏹ #{$id}", "adm:bc_cancel:{$id}"));
            }
        }

        $kb->backRow($this->translator->get('common.back', [], $lang), 'adm:menu');
        return ['text' => implode("\n", $lines), 'markup' => $kb->toArray()];
    }

    /** @return array{text: string, markup: array<string, mixed>} */
    public function welcomeScreenMenu(string $lang): array
    {
        $enabled = $this->botSettings->welcomeImageEnabled();
        $hasImg = $this->botSettings->welcomeImageFileId() !== '';
        $text = $this->translator->get('admin.welcome_menu_title', [
            'state' => $enabled ? '✅' : '⛔',
            'image' => $hasImg ? '🖼️' : '—',
        ], $lang);

        $kb = InlineKeyboard::make()
            ->row(
                InlineKeyboard::callback($this->translator->get('admin.btn_w_view_img', [], $lang), 'adm:w_view'),
                InlineKeyboard::callback($this->translator->get('admin.btn_w_upload_img', [], $lang), 'adm:w_upload')
            )
            ->row(
                InlineKeyboard::callback(($enabled ? '✅ ' : '⛔ ') . $this->translator->get('admin.btn_w_toggle_img', [], $lang), 'adm:w_toggle'),
                InlineKeyboard::callback($this->translator->get('admin.btn_w_remove_img', [], $lang), 'adm:w_remove')
            )
            ->row(
                InlineKeyboard::callback($this->translator->get('admin.btn_w_edit_title', [], $lang), 'adm:w_edit_title'),
                InlineKeyboard::callback($this->translator->get('admin.btn_w_edit_desc', [], $lang), 'adm:w_edit_desc')
            )
            ->row(InlineKeyboard::callback($this->translator->get('admin.btn_w_restore', [], $lang), 'adm:w_restore'))
            ->backRow($this->translator->get('common.back', [], $lang), 'adm:menu');

        return ['text' => $text, 'markup' => $kb->toArray()];
    }

    /** @return array{text: string, markup: array<string, mixed>} */
    public function devChannelScreen(string $lang): array
    {
        $cfg = $this->botSettings->devChannel();
        $text = $this->translator->get('admin.devch_title', [
            'state' => $cfg['enabled'] ? '✅' : '⛔',
            'url' => Translator::esc($cfg['url'] !== '' ? $cfg['url'] : '—'),
        ], $lang);

        $kb = InlineKeyboard::make()
            ->row(
                InlineKeyboard::callback(($cfg['enabled'] ? '✅ ' : '⛔ ') . $this->translator->get('admin.btn_devch_toggle', [], $lang), 'adm:devch_toggle'),
                InlineKeyboard::callback($this->translator->get('admin.btn_devch_set', [], $lang), 'adm:devch_set')
            )
            ->row(InlineKeyboard::callback($this->translator->get('admin.btn_devch_remove', [], $lang), 'adm:devch_remove'));

        if ($cfg['enabled'] && $cfg['url'] !== '') {
            $label = (string) ($cfg['labels'][$lang] ?? $this->translator->get('start.dev_channel', [], $lang));
            try {
                $kb->row(InlineKeyboard::url('👁 ' . $label, $cfg['url']));
            } catch (\InvalidArgumentException) {
            }
        }
        $kb->backRow($this->translator->get('common.back', [], $lang), 'adm:menu');

        return ['text' => $text, 'markup' => $kb->toArray()];
    }

    /** @return array{text: string, markup: array<string, mixed>} */
    public function adminsScreen(string $lang): array
    {
        $rows = $this->db->fetchAll("SELECT * FROM `bot_admins` ORDER BY `role` ASC, `id` ASC");
        $lines = [$this->translator->get('admin.admins_title', [], $lang), ''];
        $kb = InlineKeyboard::make()
            ->row(InlineKeyboard::callback($this->translator->get('admin.btn_add_admin', [], $lang), 'adm:admin_add'));

        foreach ($rows as $row) {
            $uid = (int) $row['user_id'];
            $lines[] = "• <code>{$uid}</code> — <b>{$row['role']}</b>";
            if ($row['role'] === 'delegated_admin') {
                $kb->row(InlineKeyboard::callback("🗑️ {$uid}", "adm:admin_del:{$uid}"));
            }
        }
        $kb->backRow($this->translator->get('common.back', [], $lang), 'adm:menu');
        return ['text' => implode("\n", $lines), 'markup' => $kb->toArray()];
    }

    /** @return array{text: string, markup: array<string, mixed>} */
    public function logsScreen(string $lang): array
    {
        $rows = $this->audit->latest(12);
        $lines = [$this->translator->get('admin.logs_title', [], $lang), ''];
        foreach ($rows as $r) {
            $lines[] = "• <code>{$r['created_at']}</code> — <b>" . Translator::esc((string) $r['event_type']) . "</b> [{$r['outcome']}]";
        }
        if ($rows === []) {
            $lines[] = '—';
        }
        $kb = InlineKeyboard::make()
            ->row(InlineKeyboard::callback($this->translator->get('common.refresh', [], $lang), 'adm:logs'))
            ->backRow($this->translator->get('common.back', [], $lang), 'adm:menu');
        return ['text' => implode("\n", $lines), 'markup' => $kb->toArray()];
    }

    /** @return array{text: string, markup: array<string, mixed>} */
    public function errorsScreen(string $lang): array
    {
        $lines = array_merge([$this->translator->get('admin.errors_title', [], $lang), ''], array_map(
            static fn(string $l): string => '<code>' . Translator::esc(mb_substr($l, 0, 140)) . '</code>',
            $this->logger->tail(10)
        ));
        if (count($lines) <= 2) {
            $lines[] = '—';
        }
        $kb = InlineKeyboard::make()
            ->row(InlineKeyboard::callback($this->translator->get('common.refresh', [], $lang), 'adm:errors'))
            ->backRow($this->translator->get('common.back', [], $lang), 'adm:menu');
        return ['text' => implode("\n", $lines), 'markup' => $kb->toArray()];
    }

    /** @return array{text: string, markup: array<string, mixed>} */
    public function autoRepliesScreen(string $lang): array
    {
        $rules = $this->autoReplies->listRules(null);
        $lines = [$this->translator->get('admin.autoreply_title', [], $lang), ''];
        $kb = InlineKeyboard::make()
            ->row(InlineKeyboard::callback($this->translator->get('admin.btn_ar_add', [], $lang), 'adm:ar_add'));

        foreach (array_slice($rules, 0, 10) as $r) {
            $id = (int) $r['id'];
            $trig = Translator::esc(mb_substr((string) $r['trigger_text'], 0, 24));
            $lines[] = "• [{$r['language']}] <b>{$trig}</b>";
            $kb->row(InlineKeyboard::callback("🗑️ {$trig}", "adm:ar_del:{$id}"));
        }
        $kb->backRow($this->translator->get('common.back', [], $lang), 'adm:menu');
        return ['text' => implode("\n", $lines), 'markup' => $kb->toArray()];
    }

    /** @return array{text: string, markup: array<string, mixed>} */
    public function globalSettingsScreen(string $lang): array
    {
        $maint = $this->botSettings->isMaintenance();
        $msub = (bool) $this->botSettings->get('mandatory_sub_enabled', false);
        $wImg = $this->botSettings->welcomeImageEnabled();
        $text = $this->translator->get('admin.settings_title', [
            'maint' => $maint ? '✅' : '⛔',
            'msub' => $msub ? '✅' : '⛔',
            'wimg' => $wImg ? '✅' : '⛔',
        ], $lang);

        $kb = InlineKeyboard::make()
            ->row(InlineKeyboard::callback(($maint ? '✅ ' : '⛔ ') . $this->translator->get('admin.btn_maint', [], $lang), 'adm:toggle:maint'))
            ->row(InlineKeyboard::callback(($msub ? '✅ ' : '⛔ ') . $this->translator->get('admin.btn_msub_gate', [], $lang), 'adm:toggle:msub'))
            ->row(InlineKeyboard::callback(($wImg ? '✅ ' : '⛔ ') . $this->translator->get('admin.btn_w_toggle_img', [], $lang), 'adm:w_toggle'))
            ->backRow($this->translator->get('common.back', [], $lang), 'adm:menu');
        return ['text' => $text, 'markup' => $kb->toArray()];
    }
}
