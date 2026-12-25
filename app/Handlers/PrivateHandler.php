<?php

declare(strict_types=1);

namespace App\Handlers;

use App\Admin\AdminPanel;
use App\AI\AIManager;
use App\AI\PrivateAssistant;
use App\AutoReply\AutoReplyService;
use App\Core\Encryption;
use App\Database\Database;
use App\Languages\LanguageResolver;
use App\Languages\Translator;
use App\Logging\StatsService;
use App\Middleware\MandatorySubMiddleware;
use App\Protection\Profanity\ProfanityProtection;
use App\Security\Authorization;
use App\Services\BotSettingsService;
use App\Services\BroadcastService;
use App\Services\ConversationStateService;
use App\Telegram\BotApi;
use App\Telegram\ChatResolver;
use App\Telegram\InlineKeyboard;
use App\Telegram\UpdateContext;

/**
 * Handles ALL private bot interactions:
 * - /start with custom welcome image ABOVE buttons (strictly private /start ONLY!)
 * - /admin strictly protected by server-side authorization
 * - Admin/Bot Settings buttons HIDDEN from ordinary users
 * - Mandatory subscription gate enforced before every protected feature
 * - Multi-step conversation states (welcome image upload, AI API key input, mandatory sub channel/group resolution, broadcasts, words, welcome text, auto-replies)
 */
final class PrivateHandler
{
    private Database $db;
    private BotApi $api;
    private Authorization $auth;
    private Translator $translator;
    private LanguageResolver $langResolver;
    private MandatorySubMiddleware $msub;
    private BotSettingsService $botSettings;
    private ConversationStateService $states;
    private AdminPanel $adminPanel;
    private AIManager $ai;
    private PrivateAssistant $assistant;
    private BroadcastService $broadcasts;
    private ProfanityProtection $profanity;
    private AutoReplyService $autoReplies;
    private StatsService $stats;

    public function __construct(
        Database $db,
        BotApi $api,
        Authorization $auth,
        Translator $translator,
        LanguageResolver $langResolver,
        MandatorySubMiddleware $msub,
        BotSettingsService $botSettings,
        ConversationStateService $states,
        AdminPanel $adminPanel,
        AIManager $ai,
        PrivateAssistant $assistant,
        BroadcastService $broadcasts,
        ProfanityProtection $profanity,
        AutoReplyService $autoReplies,
        StatsService $stats
    ) {
        $this->db = $db;
        $this->api = $api;
        $this->auth = $auth;
        $this->translator = $translator;
        $this->langResolver = $langResolver;
        $this->msub = $msub;
        $this->botSettings = $botSettings;
        $this->states = $states;
        $this->adminPanel = $adminPanel;
        $this->ai = $ai;
        $this->assistant = $assistant;
        $this->broadcasts = $broadcasts;
        $this->profanity = $profanity;
        $this->autoReplies = $autoReplies;
        $this->stats = $stats;
    }

    public function handle(UpdateContext $ctx): void
    {
        $userId = $ctx->getUserId();
        if ($userId === null || $ctx->message === null) {
            return;
        }
        $from = $ctx->from() ?? [];
        $this->upsertUser($from);

        $lang = $this->langResolver->forUser($userId);

        // Blocked users
        if ($this->auth->isBannedFromBot($userId)) {
            $this->api->sendMessage($userId, $this->translator->get('common.banned_from_bot', [], $lang));
            return;
        }

        // Maintenance mode (super admins exempt)
        if ($this->botSettings->isMaintenance() && !$this->auth->isSuperAdmin($userId)) {
            $this->api->sendMessage($userId, $this->translator->get('common.maintenance', [], $lang));
            return;
        }

        // Mandatory subscription middleware BEFORE every protected feature
        $subCheck = $this->msub->checkUser($userId);
        if (!$subCheck['passed']) {
            $this->msub->sendGate($userId, $lang, $subCheck['missing']);
            return;
        }

        $cmd = $ctx->getCommandName();
        if ($cmd === '/start') {
            $this->states->clear($userId, $userId);
            $this->sendStartScreen($userId, $lang, true);
            return;
        }
        if ($cmd === '/admin') {
            $this->states->clear($userId, $userId);
            if (!$this->auth->isBotAdmin($userId)) {
                $this->api->sendMessage($userId, $this->translator->get('common.unauthorized', [], $lang));
                return;
            }
            $menu = $this->adminPanel->mainMenu($lang);
            $this->api->sendMessage($userId, $menu['text'], $menu['markup']);
            return;
        }

        // Check persistent multi-step conversation state first
        $state = $this->states->get($userId, $userId);
        if ($state !== null) {
            $this->handleConversationState($ctx, $userId, $lang, $state['state'], $state['payload']);
            return;
        }

        // Otherwise route natural-language private AI group configuration requests
        $text = $ctx->getText();
        if ($text !== '') {
            $handled = $this->assistant->handleText($userId, $text, $lang);
            if (!$handled) {
                $this->sendStartScreen($userId, $lang, false);
            }
        }
    }

    /**
     * Render /start screen.
     * Custom welcome image is ONLY displayed on private /start ($includeImage = true).
     * Admin Panel / Bot Settings buttons are ONLY visible to authorized administrators!
     */
    public function sendStartScreen(int $userId, string $lang, bool $includeImage = false, ?int $editMessageId = null): void
    {
        $custom = $this->botSettings->get('welcome_screen_json', []);
        $title = (is_array($custom) && !empty($custom['titles'][$lang]))
            ? (string) $custom['titles'][$lang]
            : $this->translator->get('start.title', [], $lang);
        $desc = (is_array($custom) && !empty($custom['descriptions'][$lang]))
            ? (string) $custom['descriptions'][$lang]
            : $this->translator->get('start.description', [], $lang);
        $caption = "<b>" . Translator::esc($title) . "</b>\n\n" . Translator::esc($desc);

        $isAdmin = $this->auth->isBotAdmin($userId);
        $kb = InlineKeyboard::make()
            ->row(
                InlineKeyboard::callback($this->translator->get('menu.groups', [], $lang), 'nav:groups'),
                InlineKeyboard::callback($this->translator->get('menu.my_ai_keys', [], $lang), 'nav:aikeys')
            )
            ->row(
                InlineKeyboard::callback($this->translator->get('menu.language', [], $lang), 'nav:lang'),
                InlineKeyboard::callback($this->translator->get('menu.help', [], $lang), 'nav:help')
            );

        // Dynamic updates/development channel button (configured in DB, never hardcoded)
        $devCh = $this->botSettings->devChannel();
        if ($devCh['enabled'] && $devCh['show_in_start'] && $devCh['url'] !== '') {
            $chLabel = (string) ($devCh['labels'][$lang] ?? $this->translator->get('start.dev_channel', [], $lang));
            try {
                $kb->row(InlineKeyboard::url('📢 ' . $chLabel, $devCh['url']));
            } catch (\InvalidArgumentException) {
            }
        }

        // PRIVACY RULE: Never show Admin Panel or Bot Settings to ordinary users
        if ($isAdmin) {
            $kb->row(
                InlineKeyboard::callback($this->translator->get('menu.admin_panel', [], $lang), 'adm:menu'),
                InlineKeyboard::callback($this->translator->get('menu.bot_settings', [], $lang), 'adm:settings')
            );
        }

        if ($includeImage && $editMessageId === null && $this->botSettings->welcomeImageEnabled()) {
            $fileId = $this->botSettings->welcomeImageFileId();
            if ($fileId !== '') {
                $res = $this->api->sendPhoto($userId, $fileId, $caption, $kb->toArray(), 'HTML');
                if ($res['ok']) {
                    return;
                }
            }
        }

        if ($editMessageId !== null) {
            $res = $this->api->editMessageText($userId, $editMessageId, $caption, $kb->toArray(), 'HTML');
            if (!$res['ok']) {
                $this->api->sendMessage($userId, $caption, $kb->toArray(), 'HTML');
            }
            return;
        }
        $this->api->sendMessage($userId, $caption, $kb->toArray(), 'HTML');
    }

    /** @return array{text: string, markup: array<string, mixed>} */
    public function userAiKeysMenu(int $userId, string $lang): array
    {
        $keys = $this->ai->listUserKeys($userId);
        $lines = [$this->translator->get('ai.keys_title', [], $lang), ''];
        $kb = InlineKeyboard::make()
            ->row(
                InlineKeyboard::callback('+ Gemini', 'aikey_add:gemini'),
                InlineKeyboard::callback('+ Groq', 'aikey_add:groq'),
                InlineKeyboard::callback('+ OpenRouter', 'aikey_add:openrouter')
            );

        foreach ($keys as $k) {
            $id = (int) $k['id'];
            $state = !empty($k['is_active']) ? '🟢' : '⚪';
            $star = !empty($k['is_default']) ? '⭐ ' : '';
            $preview = Encryption::maskPreview((string) $k['key_last4']);
            $lines[] = "{$state} {$star}<b>" . strtoupper((string) $k['provider_code']) . "</b> — " . Translator::esc((string) $k['label']) . " (<code>{$preview}</code>)";
            $kb->row(
                InlineKeyboard::callback("🧪 #{$id}", "aikey_test:{$id}"),
                InlineKeyboard::callback("⭐ #{$id}", "aikey_def:{$id}"),
                InlineKeyboard::callback('🗑️', "aikey_del:{$id}")
            );
        }
        if ($keys === []) {
            $lines[] = $this->translator->get('ai.keys_empty', [], $lang);
        }

        $kb->backRow($this->translator->get('common.back', [], $lang), 'nav:main');
        return ['text' => implode("\n", $lines), 'markup' => $kb->toArray()];
    }

    /** @param array<string, mixed> $payload */
    private function handleConversationState(UpdateContext $ctx, int $userId, string $lang, string $state, array $payload): void
    {
        $text = $ctx->getText();
        $msg = $ctx->message ?? [];

        // 1. Admin uploading new welcome image
        if ($state === 'admin_upload_welcome_img') {
            if (!$this->auth->isSuperAdmin($userId)) {
                $this->states->clear($userId, $userId);
                return;
            }
            if (!isset($msg['photo']) || !is_array($msg['photo']) || $msg['photo'] === []) {
                $this->api->sendMessage($userId, $this->translator->get('admin.send_valid_photo', [], $lang));
                return;
            }
            $largest = end($msg['photo']);
            $fileId = is_array($largest) ? (string) ($largest['file_id'] ?? '') : '';
            if ($fileId === '') {
                $this->api->sendMessage($userId, $this->translator->get('admin.send_valid_photo', [], $lang));
                return;
            }
            $this->botSettings->set('welcome_image_file_id', $fileId, 'string', $userId);
            $this->botSettings->set('welcome_image_enabled', true, 'bool', $userId);
            $this->states->clear($userId, $userId);
            $this->api->sendMessage($userId, $this->translator->get('admin.welcome_img_saved', [], $lang), InlineKeyboard::make()->backRow($this->translator->get('common.back', [], $lang), 'adm:welcome')->toArray());
            return;
        }

        // 2. Admin editing welcome title/description
        if ($state === 'admin_edit_welcome_title' || $state === 'admin_edit_welcome_desc') {
            if (!$this->auth->isSuperAdmin($userId)) {
                $this->states->clear($userId, $userId);
                return;
            }
            $custom = $this->botSettings->get('welcome_screen_json', []);
            if (!is_array($custom)) {
                $custom = [];
            }
            $bucket = $state === 'admin_edit_welcome_title' ? 'titles' : 'descriptions';
            $custom[$bucket][$lang] = mb_substr($text, 0, $bucket === 'titles' ? 120 : 700);
            $this->botSettings->set('welcome_screen_json', $custom, 'json', $userId);
            $this->states->clear($userId, $userId);
            $this->api->sendMessage($userId, $this->translator->get('common.saved', [], $lang), InlineKeyboard::make()->backRow($this->translator->get('common.back', [], $lang), 'adm:welcome')->toArray());
            return;
        }

        // 3. Admin adding Mandatory Subscription channel/group/website
        if ($state === 'admin_add_msub') {
            if (!$this->auth->isBotAdmin($userId)) {
                $this->states->clear($userId, $userId);
                return;
            }
            $sourceType = (string) ($payload['source_type'] ?? 'channel');
            $parsed = ChatResolver::parseInput($msg);

            if ($sourceType === 'website') {
                if ($parsed['kind'] !== 'website') {
                    $this->api->sendMessage($userId, $this->translator->get('admin.msub_invalid_web', [], $lang));
                    return;
                }
                $url = (string) $parsed['invite_url'];
                $host = (string) (parse_url($url, PHP_URL_HOST) ?: 'Website');
                $this->db->execute("
                    INSERT INTO `mandatory_subscriptions` (`source_type`, `chat_id`, `title`, `invite_url`, `bot_is_admin`, `is_verified`, `is_active`, `added_by`, `verified_at`)
                    VALUES ('website', NULL, ?, ?, 0, 1, 1, ?, UTC_TIMESTAMP())
                ", [$host, $url, $userId]);
                $this->states->clear($userId, $userId);
                $this->api->sendMessage($userId, $this->translator->get('admin.msub_saved', ['title' => Translator::esc($host), 'id' => '—', 'type' => 'website'], $lang), InlineKeyboard::make()->backRow($this->translator->get('common.back', [], $lang), 'adm:msub')->toArray());
                return;
            }

            $verify = ChatResolver::verifyWithTelegram($this->api, $parsed);
            if (!$verify['ok']) {
                $errKey = match ($verify['error_code']) {
                    'private_invite_needs_forward' => 'admin.msub_err_private_invite',
                    'bot_not_admin' => 'admin.msub_err_not_admin',
                    'chat_unreachable' => 'admin.msub_err_unreachable',
                    default => 'admin.msub_err_invalid',
                };
                $this->api->sendMessage($userId, $this->translator->get($errKey, [], $lang));
                return;
            }

            // Prevent duplicate records for the same chat_id
            $this->db->execute("
                INSERT INTO `mandatory_subscriptions` (`source_type`, `chat_id`, `username`, `title`, `invite_url`, `bot_is_admin`, `is_verified`, `is_active`, `added_by`, `verified_at`)
                VALUES (?, ?, ?, ?, ?, 1, 1, 1, ?, UTC_TIMESTAMP())
                ON DUPLICATE KEY UPDATE
                    `username` = VALUES(`username`),
                    `title` = VALUES(`title`),
                    `invite_url` = COALESCE(VALUES(`invite_url`), `invite_url`),
                    `bot_is_admin` = 1,
                    `is_verified` = 1,
                    `is_active` = 1,
                    `verified_at` = UTC_TIMESTAMP()
            ", [
                $verify['chat_type'],
                $verify['chat_id'],
                $verify['username'],
                $verify['title'],
                $verify['invite_url'] ?? '',
                $userId,
            ]);
            $this->states->clear($userId, $userId);
            $this->api->sendMessage($userId, $this->translator->get('admin.msub_saved', [
                'title' => Translator::esc((string) $verify['title']),
                'id' => (string) $verify['chat_id'],
                'type' => (string) $verify['chat_type'],
            ], $lang), InlineKeyboard::make()->backRow($this->translator->get('common.back', [], $lang), 'adm:msub')->toArray());
            return;
        }

        // 4. User adding their own encrypted AI API key
        if ($state === 'user_add_ai_key') {
            $provider = (string) ($payload['provider'] ?? 'gemini');
            // Delete the plaintext API key message from chat history immediately for security!
            $msgId = $ctx->getMessageId();
            if ($msgId !== null) {
                $this->api->deleteMessage($userId, $msgId);
            }
            $res = $this->ai->addUserKey($userId, $provider, $text, '', null, true);
            $this->states->clear($userId, $userId);
            if ($res['ok']) {
                $menu = $this->userAiKeysMenu($userId, $lang);
                $this->api->sendMessage($userId, $this->translator->get('ai.key_added_ok', ['last4' => (string) $res['last4']], $lang) . "\n\n" . $menu['text'], $menu['markup']);
            } else {
                $this->api->sendMessage($userId, $this->translator->get('ai.key_added_fail', ['error' => Translator::esc((string) ($res['error'] ?? 'Invalid key'))], $lang), InlineKeyboard::make()->backRow($this->translator->get('common.back', [], $lang), 'nav:aikeys')->toArray());
            }
            return;
        }

        // 5. Admin creating a broadcast (text/photo/video/document/forward)
        if ($state === 'admin_broadcast_compose') {
            if (!$this->auth->isBotAdmin($userId)) {
                $this->states->clear($userId, $userId);
                return;
            }
            $target = (string) ($payload['target_type'] ?? 'all_users');
            $contentType = 'text';
            $mediaId = null;
            $fwdChat = null;
            $fwdMsg = null;

            if (isset($msg['forward_origin']) || isset($msg['forward_from_chat'])) {
                $contentType = 'forward';
                $fwdChat = (int) ($msg['forward_from_chat']['id'] ?? $userId);
                $fwdMsg = (int) ($ctx->getMessageId() ?? 0);
            } elseif (!empty($msg['photo'])) {
                $contentType = 'photo';
                $largest = end($msg['photo']);
                $mediaId = is_array($largest) ? (string) ($largest['file_id'] ?? '') : null;
            } elseif (!empty($msg['video']['file_id'])) {
                $contentType = 'video';
                $mediaId = (string) $msg['video']['file_id'];
            } elseif (!empty($msg['document']['file_id'])) {
                $contentType = 'document';
                $mediaId = (string) $msg['document']['file_id'];
            }

            $bcId = $this->broadcasts->create($userId, $target, $contentType, $text, $mediaId, $fwdChat, $fwdMsg);
            $this->states->clear($userId, $userId);
            $this->api->sendMessage($userId, $this->translator->get('admin.bc_queued', ['id' => $bcId], $lang), InlineKeyboard::make()->backRow($this->translator->get('common.back', [], $lang), 'adm:bc')->toArray());
            return;
        }

        // 6. Admin setting dev channel
        if ($state === 'admin_set_devch') {
            if (!$this->auth->isSuperAdmin($userId)) {
                $this->states->clear($userId, $userId);
                return;
            }
            $parsed = ChatResolver::parseInput($msg);
            $url = (string) ($parsed['invite_url'] ?? '');
            if ($url === '' || !preg_match('~^https://~i', $url)) {
                $this->api->sendMessage($userId, $this->translator->get('admin.devch_invalid', [], $lang));
                return;
            }
            $cfg = $this->botSettings->devChannel();
            $cfg['url'] = $url;
            $cfg['enabled'] = true;
            $cfg['username'] = is_string($parsed['identifier']) ? $parsed['identifier'] : '';
            $this->botSettings->set('dev_channel_json', $cfg, 'json', $userId);
            $this->states->clear($userId, $userId);
            $this->api->sendMessage($userId, $this->translator->get('common.saved', [], $lang), InlineKeyboard::make()->backRow($this->translator->get('common.back', [], $lang), 'adm:devch')->toArray());
            return;
        }

        // 7. Admin adding banned/allowed word for group
        if ($state === 'grp_add_banword' || $state === 'grp_add_allowword') {
            $chatId = (int) ($payload['chat_id'] ?? 0);
            if ($chatId < 0 && $this->auth->canEditGroupSettings($chatId, $userId)) {
                if ($state === 'grp_add_banword') {
                    $this->profanity->addWord($chatId, $text, false, 'all', 'medium', 'warn', $userId);
                } else {
                    $this->profanity->addAllowedWord($chatId, $text, $userId);
                }
            }
            $this->states->clear($userId, $userId);
            $this->api->sendMessage($userId, $this->translator->get('common.saved', [], $lang), InlineKeyboard::make()->backRow($this->translator->get('common.back', [], $lang), "grp:{$chatId}:p:profanity")->toArray());
            return;
        }

        // 8. Admin adding auto-reply rule ("trigger => response1 | response2")
        if ($state === 'admin_ar_add' || $state === 'grp_ar_add') {
            $chatId = $state === 'grp_ar_add' ? (int) ($payload['chat_id'] ?? 0) : null;
            $parts = explode('=>', $text, 2);
            if (count($parts) === 2) {
                $responses = array_map('trim', explode('|', $parts[1]));
                $this->autoReplies->addRule($chatId, trim($parts[0]), $responses, 'auto', 'contains', $userId);
                $this->states->clear($userId, $userId);
                $back = $chatId !== null ? "grp:{$chatId}:ar" : 'adm:autoreply';
                $this->api->sendMessage($userId, $this->translator->get('common.saved', [], $lang), InlineKeyboard::make()->backRow($this->translator->get('common.back', [], $lang), $back)->toArray());
            } else {
                $this->api->sendMessage($userId, $this->translator->get('ar.format_hint', [], $lang));
            }
            return;
        }

        // 9. Admin lookup user by numeric ID
        if ($state === 'admin_user_lookup') {
            $this->states->clear($userId, $userId);
            $targetId = (int) preg_replace('/\D/', '', $text);
            $screen = $this->adminPanel->userDetailScreen($targetId, $lang);
            $this->api->sendMessage($userId, $screen['text'], $screen['markup']);
            return;
        }

        // 10. Admin adding delegated bot admin by Telegram ID
        if ($state === 'admin_add_bot_admin' && $this->auth->isSuperAdmin($userId)) {
            $newAdminId = (int) preg_replace('/\D/', '', $text);
            if ($newAdminId > 0) {
                $this->db->execute("
                    INSERT IGNORE INTO `bot_admins` (`user_id`, `role`, `permissions_json`, `added_by`)
                    VALUES (?, 'delegated_admin', '{}', ?)
                ", [$newAdminId, $userId]);
            }
            $this->states->clear($userId, $userId);
            $screen = $this->adminPanel->adminsScreen($lang);
            $this->api->sendMessage($userId, $screen['text'], $screen['markup']);
            return;
        }

        // 11. Admin editing mandatory subscription gate message
        if ($state === 'admin_msub_msg' && $this->auth->isBotAdmin($userId)) {
            $cur = $this->botSettings->get('mandatory_sub_message_json', []);
            if (!is_array($cur)) {
                $cur = [];
            }
            $cur[$lang] = mb_substr($text, 0, 800);
            $this->botSettings->set('mandatory_sub_message_json', $cur, 'json', $userId);
            $this->states->clear($userId, $userId);
            $this->api->sendMessage($userId, $this->translator->get('common.saved', [], $lang), InlineKeyboard::make()->backRow($this->translator->get('common.back', [], $lang), 'adm:msub')->toArray());
            return;
        }

        // 12. Group welcome/goodbye custom text
        if (($state === 'grp_welcome_text' || $state === 'grp_goodbye_text') && isset($payload['chat_id'])) {
            $chatId = (int) $payload['chat_id'];
            if ($this->auth->canEditGroupSettings($chatId, $userId)) {
                $table = $state === 'grp_welcome_text' ? 'welcome_settings' : 'goodbye_settings';
                $gLang = $this->langResolver->forGroup($chatId);
                $rawJson = (string) ($this->db->scalar("SELECT `templates_json` FROM `{$table}` WHERE `chat_id` = ?", [$chatId]) ?: '{}');
                $tpls = json_decode($rawJson, true);
                if (!is_array($tpls)) {
                    $tpls = [];
                }
                $tpls[$gLang] = array_values(array_filter(array_map('trim', explode('---', $text))));
                $this->db->execute("UPDATE `{$table}` SET `templates_json` = ? WHERE `chat_id` = ?", [json_encode($tpls, JSON_UNESCAPED_UNICODE), $chatId]);
            }
            $this->states->clear($userId, $userId);
            $this->api->sendMessage($userId, $this->translator->get('common.saved', [], $lang), InlineKeyboard::make()->backRow($this->translator->get('common.back', [], $lang), "grp:{$chatId}:welcome")->toArray());
            return;
        }

        $this->states->clear($userId, $userId);
    }

    /** @param array<string, mixed> $from */
    private function upsertUser(array $from): void
    {
        if (empty($from['id'])) {
            return;
        }
        // IMPORTANT: On duplicate update, DO NOT overwrite `language`! Language selection is strictly persistent!
        $this->db->execute("
            INSERT INTO `users` (`telegram_id`, `username`, `first_name`, `last_name`, `language`, `is_bot`, `has_started_private`, `is_active`, `last_seen_at`)
            VALUES (?, ?, ?, ?, 'ar', ?, 1, 1, UTC_TIMESTAMP())
            ON DUPLICATE KEY UPDATE
                `username` = VALUES(`username`),
                `first_name` = VALUES(`first_name`),
                `last_name` = VALUES(`last_name`),
                `has_started_private` = 1,
                `is_active` = 1,
                `last_seen_at` = UTC_TIMESTAMP()
        ", [
            (int) $from['id'],
            !empty($from['username']) ? (string) $from['username'] : null,
            mb_substr((string) ($from['first_name'] ?? ''), 0, 255),
            !empty($from['last_name']) ? mb_substr((string) $from['last_name'], 0, 255) : null,
            !empty($from['is_bot']) ? 1 : 0,
        ]);
    }
}
