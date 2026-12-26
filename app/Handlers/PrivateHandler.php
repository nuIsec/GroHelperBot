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
use App\Protection\ProtectionSettingsService;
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
 * - Balanced /start screen with custom welcome image ABOVE buttons (strictly private /start ONLY!)
 * - /admin strictly protected by server-side authorization
 * - Admin/Bot Settings buttons HIDDEN from ordinary users
 * - Mandatory subscription gate (channels, groups, AND external websites) enforced before every protected feature
 * - Multi-step conversation states including dynamic AI model discovery/selection/testing and instant group/channel linking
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
    private ProtectionSettingsService $protSettings;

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
        StatsService $stats,
        ProtectionSettingsService $protSettings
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
        $this->protSettings = $protSettings;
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

        // Mandatory subscription middleware BEFORE every protected feature/command/message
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
     * Render visually balanced /start screen.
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

        // Keep caption cleanly under Telegram's 1024-char photo caption limit
        $caption = "<b>" . Translator::esc($title) . "</b>\n\n" . Translator::esc($desc);
        if (mb_strlen(strip_tags($caption)) > 980) {
            $caption = mb_substr($caption, 0, 980) . '…';
        }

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
                $kb->row(InlineKeyboard::url('📢 ' . mb_substr($chLabel, 0, 30), $devCh['url']));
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
            $this->api->smartEdit($userId, $editMessageId, $caption, $kb->toArray(), 'HTML');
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
            $modelLabel = !empty($k['preferred_model']) ? (string) $k['preferred_model'] : 'default';
            $testBadge = $k['last_test_ok'] === null ? '' : (!empty($k['last_test_ok']) ? ' ✅' : ' ❌');
            $lines[] = "{$state} {$star}<b>" . strtoupper((string) $k['provider_code']) . "</b>{$testBadge} — <code>{$preview}</code>\n    └ <code>" . Translator::esc(mb_substr($modelLabel, 0, 42)) . "</code>";
            $kb->row(
                InlineKeyboard::callback("🧪 #{$id}", "aikey_test:{$id}"),
                InlineKeyboard::callback("🔄", "aikey_mod:{$id}"),
                InlineKeyboard::callback("⭐", "aikey_def:{$id}"),
                InlineKeyboard::callback("🗑️", "aikey_del:{$id}")
            );
        }
        if ($keys === []) {
            $lines[] = $this->translator->get('ai.keys_empty', [], $lang);
        }

        $kb->backRow($this->translator->get('common.back', [], $lang), 'nav:main');
        return ['text' => implode("\n", $lines), 'markup' => $kb->toArray()];
    }

    /**
     * Build paginated inline model picker screen from live provider /models results.
     *
     * @param string[] $models
     * @return array{text: string, markup: array<string, mixed>}
     */
    public function buildModelPickerScreen(
        string $provider,
        array $models,
        int $page,
        string $lang,
        string $mode = 'add',
        ?string $currentModel = null,
        ?string $errorNotice = null
    ): array {
        $perPage = 8;
        $total = count($models);
        $totalPages = max(1, (int) ceil($total / $perPage));
        $page = max(1, min($totalPages, $page));
        $slice = array_slice($models, ($page - 1) * $perPage, $perPage, true);

        $lines = [
            $this->translator->get('ai.pick_model_title', [
                'provider' => strtoupper($provider),
                'count' => $total,
            ], $lang),
        ];
        if ($currentModel !== null && $currentModel !== '') {
            $lines[] = $this->translator->get('ai.current_model', ['model' => Translator::esc($currentModel)], $lang);
        }
        if ($errorNotice !== null && $errorNotice !== '') {
            $lines[] = '';
            $lines[] = $errorNotice;
        }

        $kb = InlineKeyboard::make();
        $row = [];
        foreach ($slice as $idx => $modelId) {
            $short = mb_strlen($modelId) > 22 ? mb_substr($modelId, 0, 21) . '…' : $modelId;
            $mark = ($currentModel !== null && $currentModel === $modelId) ? '✅ ' : '';
            $row[] = InlineKeyboard::callback($mark . $short, "aimod_pk:{$idx}");
            if (count($row) === 2) {
                $kb->row(...$row);
                $row = [];
            }
        }
        if ($row !== []) {
            $kb->row(...$row);
        }

        if ($totalPages > 1) {
            $kb->paginationRow($page, $totalPages, 'aimod_pg');
        }

        $kb->row(InlineKeyboard::callback($this->translator->get('ai.btn_custom_model', [], $lang), 'aimod_cust'));
        if ($mode === 'add' && $errorNotice !== null) {
            $kb->row(InlineKeyboard::callback($this->translator->get('ai.btn_save_anyway', [], $lang), 'aimod_save_any'));
        }
        $kb->backRow($this->translator->get('common.cancel', [], $lang), 'aimod_cancel');

        return ['text' => implode("\n", $lines), 'markup' => $kb->toArray()];
    }

    /**
     * Build the "My Groups & Channels" screen with instant add/link buttons.
     *
     * @return array{text: string, markup: array<string, mixed>}
     */
    public function buildGroupsMenu(int $userId, string $lang): array
    {
        $groups = $this->auth->listManagedGroups($userId);
        $kb = InlineKeyboard::make();

        foreach ($groups as $g) {
            $cid = (int) $g['chat_id'];
            $isChannel = ($g['chat_type'] ?? '') === 'channel';
            $icon = empty($g['bot_is_admin']) ? '⚠️' : ($isChannel ? '📢' : '🛡️');
            $kb->row(InlineKeyboard::callback("{$icon} " . mb_substr((string) ($g['title'] ?: $cid), 0, 28), "grp:{$cid}:open"));
        }

        // Instant link-by-ID/username/forward button
        $kb->row(InlineKeyboard::callback($this->translator->get('groups.btn_link_chat', [], $lang), 'nav:grp_link'));

        // Official Telegram deep-links to add bot directly as group or channel admin
        $botUser = $this->api->getBotUsername();
        if ($botUser !== null && $botUser !== '') {
            try {
                $kb->row(
                    InlineKeyboard::url($this->translator->get('groups.btn_add_group', [], $lang), "https://t.me/{$botUser}?startgroup=true&admin=delete_messages+restrict_members+invite_users"),
                    InlineKeyboard::url($this->translator->get('groups.btn_add_channel', [], $lang), "https://t.me/{$botUser}?startchannel=true&admin=post_messages+edit_messages+delete_messages")
                );
            } catch (\InvalidArgumentException) {
            }
        }

        $kb->backRow($this->translator->get('common.back', [], $lang), 'nav:main');
        $txt = $groups !== []
            ? $this->translator->get('groups.pick', [], $lang)
            : $this->translator->get('groups.none_managed', [], $lang);

        return ['text' => $txt, 'markup' => $kb->toArray()];
    }

    /**
     * Test a chosen model (for either new draft key or existing saved key) and return response screen.
     */
    public function testAndApplySelectedModel(int $userId, string $model, string $lang, ?int $editMessageId = null): void
    {
        $stateRow = $this->states->get($userId, $userId);
        if ($stateRow === null || !in_array($stateRow['state'], ['user_pick_ai_model', 'user_custom_ai_model'], true)) {
            $menu = $this->userAiKeysMenu($userId, $lang);
            $this->sendOrEdit($userId, $menu['text'], $menu['markup'], $editMessageId);
            return;
        }

        $payload = $stateRow['payload'];
        $provider = (string) ($payload['provider'] ?? 'gemini');
        $mode = (string) ($payload['mode'] ?? 'add');
        $models = is_array($payload['models'] ?? null) ? array_values($payload['models']) : [];
        $model = mb_substr(trim($model), 0, 120);

        if ($model === '') {
            $screen = $this->buildModelPickerScreen($provider, $models, 1, $lang, $mode, null, $this->translator->get('ai.model_empty', [], $lang));
            $this->sendOrEdit($userId, $screen['text'], $screen['markup'], $editMessageId);
            return;
        }

        if ($mode === 'edit') {
            $keyId = (int) ($payload['key_id'] ?? 0);
            $res = $this->ai->updateUserKeyModel($userId, $keyId, $model, true);
            if ($res['ok']) {
                $this->states->clear($userId, $userId);
                $menu = $this->userAiKeysMenu($userId, $lang);
                $notice = $this->translator->get('ai.model_updated_ok', [
                    'model' => Translator::esc($model),
                    'ms' => $res['latency_ms'],
                ], $lang);
                $this->sendOrEdit($userId, $notice . "\n\n" . $menu['text'], $menu['markup'], $editMessageId);
            } else {
                $payload['selected_model'] = $model;
                $this->states->set($userId, $userId, 'user_pick_ai_model', $payload, 900);
                $errNotice = $this->translator->get('ai.model_test_fail', [
                    'model' => Translator::esc($model),
                    'error' => Translator::esc(mb_substr((string) ($res['error'] ?? 'Unknown error'), 0, 220)),
                ], $lang);
                $screen = $this->buildModelPickerScreen($provider, $models, 1, $lang, $mode, $payload['current_model'] ?? null, $errNotice);
                $this->sendOrEdit($userId, $screen['text'], $screen['markup'], $editMessageId);
            }
            return;
        }

        // Draft add flow: decrypt temporarily, test chosen model, save only on success (or keep draft so user can pick another!)
        $enc = is_array($payload['enc'] ?? null) ? $payload['enc'] : [];
        try {
            $plainKey = $this->ai->decryptDraft($enc);
        } catch (\Throwable) {
            $this->states->clear($userId, $userId);
            $this->sendOrEdit($userId, $this->translator->get('common.token_expired', [], $lang), InlineKeyboard::make()->backRow($this->translator->get('common.back', [], $lang), 'nav:aikeys')->toArray(), $editMessageId);
            return;
        }

        $test = $this->ai->testDraftKey($provider, $plainKey, $model);
        if ($test['ok']) {
            $saved = $this->ai->saveVerifiedUserKey($userId, $provider, $plainKey, $model, 1);
            $this->states->clear($userId, $userId);
            if ($saved['ok']) {
                $menu = $this->userAiKeysMenu($userId, $lang);
                $notice = $this->translator->get('ai.key_added_ok_model', [
                    'provider' => strtoupper($provider),
                    'model' => Translator::esc($model),
                    'last4' => (string) $saved['last4'],
                    'ms' => $test['latency_ms'],
                ], $lang);
                $this->sendOrEdit($userId, $notice . "\n\n" . $menu['text'], $menu['markup'], $editMessageId);
            } else {
                $this->sendOrEdit($userId, $this->translator->get('ai.key_added_fail', ['error' => Translator::esc((string) ($saved['error'] ?? 'Error'))], $lang), InlineKeyboard::make()->backRow($this->translator->get('common.back', [], $lang), 'nav:aikeys')->toArray(), $editMessageId);
            }
            return;
        }

        // Model test failed — keep encrypted draft so user can immediately click another model from the live list!
        $payload['selected_model'] = $model;
        $this->states->set($userId, $userId, 'user_pick_ai_model', $payload, 900);
        $errNotice = $this->translator->get('ai.model_test_fail', [
            'model' => Translator::esc($model),
            'error' => Translator::esc(mb_substr((string) ($test['error'] ?? 'Unknown error'), 0, 220)),
        ], $lang);
        $screen = $this->buildModelPickerScreen($provider, $models, 1, $lang, 'add', null, $errNotice);
        $this->sendOrEdit($userId, $screen['text'], $screen['markup'], $editMessageId);
    }

    /** @param array<string, mixed> $payload */
    private function handleConversationState(UpdateContext $ctx, int $userId, string $lang, string $state, array $payload): void
    {
        $text = $ctx->getText();
        $msg = $ctx->message ?? [];

        // 0. User linking a group or channel directly by link / @username / ID / forwarded message
        if ($state === 'user_link_group') {
            $parsed = ChatResolver::parseInput($msg);
            if ($parsed['kind'] === 'website' || $parsed['kind'] === 'invalid') {
                $this->api->sendMessage($userId, $this->translator->get('admin.msub_err_invalid', [], $lang), InlineKeyboard::make()->backRow($this->translator->get('common.cancel', [], $lang), 'nav:groups')->toArray());
                return;
            }
            if (($parsed['needs_forward'] ?? false) === true) {
                $this->api->sendMessage($userId, $this->translator->get('admin.msub_err_private_invite', [], $lang), InlineKeyboard::make()->backRow($this->translator->get('common.cancel', [], $lang), 'nav:groups')->toArray());
                return;
            }
            $verify = ChatResolver::verifyWithTelegram($this->api, $parsed);
            if (!$verify['ok'] || empty($verify['chat_id'])) {
                $errKey = match ($verify['error_code']) {
                    'bot_not_admin' => 'admin.msub_err_not_admin',
                    'chat_unreachable' => 'admin.msub_err_unreachable',
                    default => 'admin.msub_err_invalid',
                };
                $this->api->sendMessage($userId, $this->translator->get($errKey, [], $lang), InlineKeyboard::make()->backRow($this->translator->get('common.cancel', [], $lang), 'nav:groups')->toArray());
                return;
            }
            $chatId = (int) $verify['chat_id'];
            $isSuper = $this->auth->isSuperAdmin($userId);
            $userAdm = $this->auth->verifyTelegramGroupAdmin($chatId, $userId, true);
            if (!$isSuper && !$userAdm['is_admin']) {
                $this->api->sendMessage($userId, $this->translator->get('groups.link_not_admin', [], $lang), InlineKeyboard::make()->backRow($this->translator->get('common.back', [], $lang), 'nav:groups')->toArray());
                return;
            }
            $chatType = (string) ($verify['chat_type'] === 'channel' ? 'channel' : 'supergroup');
            $title = mb_substr((string) ($verify['title'] ?? $chatId), 0, 255);
            $this->db->execute("
                INSERT INTO `groups` (`chat_id`, `title`, `username`, `chat_type`, `owner_telegram_id`, `bot_is_admin`, `is_active`)
                VALUES (?, ?, ?, ?, ?, 1, 1)
                ON DUPLICATE KEY UPDATE
                    `title` = VALUES(`title`),
                    `username` = VALUES(`username`),
                    `chat_type` = VALUES(`chat_type`),
                    `owner_telegram_id` = COALESCE(`owner_telegram_id`, VALUES(`owner_telegram_id`)),
                    `bot_is_admin` = 1,
                    `is_active` = 1
            ", [$chatId, $title, $verify['username'], $chatType, $userId]);
            $this->protSettings->ensureGroupRows($chatId);
            $this->states->clear($userId, $userId);

            $typeLabel = $chatType === 'channel'
                ? $this->translator->get('groups.type_channel', [], $lang)
                : $this->translator->get('groups.type_group', [], $lang);
            $kb = InlineKeyboard::make()
                ->row(InlineKeyboard::callback($this->translator->get('groups.btn_open_settings', [], $lang), "grp:{$chatId}:open"))
                ->backRow($this->translator->get('menu.groups', [], $lang), 'nav:groups');
            $this->api->sendMessage($userId, $this->translator->get('groups.linked_ok', [
                'type' => $typeLabel,
                'title' => Translator::esc($title),
            ], $lang), $kb->toArray());
            return;
        }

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
                // Auto-enable mandatory subscription gate so newly added source takes effect immediately
                $this->botSettings->set('mandatory_sub_enabled', true, 'bool', $userId);
                $this->states->clear($userId, $userId);
                $msgOut = $this->translator->get('admin.msub_saved', ['title' => Translator::esc($host), 'id' => '—', 'type' => 'website'], $lang)
                    . "\n\n" . $this->translator->get('admin.msub_admin_note', [], $lang);
                $this->api->sendMessage($userId, $msgOut, InlineKeyboard::make()->backRow($this->translator->get('common.back', [], $lang), 'adm:msub')->toArray());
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
            // Auto-enable mandatory subscription gate so newly added source takes effect immediately
            $this->botSettings->set('mandatory_sub_enabled', true, 'bool', $userId);
            $this->states->clear($userId, $userId);
            $msgOut = $this->translator->get('admin.msub_saved', [
                'title' => Translator::esc((string) $verify['title']),
                'id' => (string) $verify['chat_id'],
                'type' => (string) $verify['chat_type'],
            ], $lang) . "\n\n" . $this->translator->get('admin.msub_admin_note', [], $lang);
            $this->api->sendMessage($userId, $msgOut, InlineKeyboard::make()->backRow($this->translator->get('common.back', [], $lang), 'adm:msub')->toArray());
            return;
        }

        // 4. User adding their own encrypted AI API key -> fetch live models & let user pick + test!
        if ($state === 'user_add_ai_key') {
            $provider = (string) ($payload['provider'] ?? 'gemini');
            // Delete the plaintext API key message from chat history immediately for security!
            $msgId = $ctx->getMessageId();
            if ($msgId !== null) {
                $this->api->deleteMessage($userId, $msgId);
            }
            $plainKey = trim($text);
            if (strlen($plainKey) < 12) {
                $this->api->sendMessage(
                    $userId,
                    $this->translator->get('ai.key_added_fail', ['error' => 'API key is too short'], $lang),
                    InlineKeyboard::make()->backRow($this->translator->get('common.back', [], $lang), 'nav:aikeys')->toArray()
                );
                return;
            }

            $listRes = $this->ai->listModelsForDraft($provider, $plainKey);
            $enc = $this->ai->encryptDraft($plainKey);

            if (!$listRes['ok'] || $listRes['models'] === []) {
                // Allow user to still enter a custom model ID manually if /models failed (e.g. restricted key)
                $this->states->set($userId, $userId, 'user_custom_ai_model', [
                    'provider' => $provider,
                    'mode' => 'add',
                    'enc' => $enc,
                    'models' => [],
                ], 900);
                $errMsg = $this->translator->get('ai.models_fetch_fail', [
                    'provider' => strtoupper($provider),
                    'error' => Translator::esc(mb_substr((string) ($listRes['error'] ?? 'Unknown error'), 0, 220)),
                ], $lang);
                $this->api->sendMessage(
                    $userId,
                    $errMsg,
                    InlineKeyboard::make()->backRow($this->translator->get('common.cancel', [], $lang), 'aimod_cancel')->toArray()
                );
                return;
            }

            $models = $listRes['models'];
            $this->states->set($userId, $userId, 'user_pick_ai_model', [
                'provider' => $provider,
                'mode' => 'add',
                'enc' => $enc,
                'models' => $models,
            ], 900);

            $screen = $this->buildModelPickerScreen($provider, $models, 1, $lang, 'add');
            $this->api->sendMessage($userId, $screen['text'], $screen['markup']);
            return;
        }

        // 4b. User typing a custom model ID manually
        if ($state === 'user_custom_ai_model') {
            $this->testAndApplySelectedModel($userId, $text, $lang);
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
                // Support Bot API 7.x forward_origin alongside legacy forward_from_chat
                $fwdChat = (int) (
                    $msg['forward_origin']['chat']['id']
                    ?? $msg['forward_origin']['sender_chat']['id']
                    ?? $msg['forward_from_chat']['id']
                    ?? $userId
                );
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

    /** @param array<string, mixed>|null $markup */
    private function sendOrEdit(int $userId, string $text, ?array $markup, ?int $editMessageId): void
    {
        if ($editMessageId !== null) {
            $this->api->smartEdit($userId, $editMessageId, $text, $markup);
        } else {
            $this->api->sendMessage($userId, $text, $markup);
        }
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
