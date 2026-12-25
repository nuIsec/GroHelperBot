<?php

declare(strict_types=1);

namespace App\Handlers;

use App\Admin\AdminPanel;
use App\Admin\GroupPanel;
use App\AI\AIManager;
use App\AI\PrivateAssistant;
use App\AutoReply\AutoReplyService;
use App\Database\Database;
use App\Languages\LanguageResolver;
use App\Languages\Translator;
use App\Middleware\MandatorySubMiddleware;
use App\Protection\Captcha\CaptchaService;
use App\Protection\ProtectionSettingsService;
use App\Security\Authorization;
use App\Security\CallbackGuard;
use App\Services\BotSettingsService;
use App\Services\BroadcastService;
use App\Services\ConversationStateService;
use App\Telegram\BotApi;
use App\Telegram\ChatResolver;
use App\Telegram\CommandRegistry;
use App\Telegram\InlineKeyboard;
use App\Telegram\UpdateContext;

/**
 * Central callback_query router with strict server-side authorization,
 * actor-bound token validation, and Mandatory Subscription enforcement.
 */
final class CallbackHandler
{
    private Database $db;
    private BotApi $api;
    private Authorization $auth;
    private CallbackGuard $callbacks;
    private Translator $translator;
    private LanguageResolver $langResolver;
    private MandatorySubMiddleware $msub;
    private CaptchaService $captcha;
    private ProtectionSettingsService $protSettings;
    private BotSettingsService $botSettings;
    private ConversationStateService $states;
    private AdminPanel $adminPanel;
    private GroupPanel $groupPanel;
    private PrivateHandler $privateHandler;
    private PrivateAssistant $assistant;
    private AIManager $ai;
    private BroadcastService $broadcasts;
    private AutoReplyService $autoReplies;
    private CommandRegistry $commands;

    public function __construct(
        Database $db,
        BotApi $api,
        Authorization $auth,
        CallbackGuard $callbacks,
        Translator $translator,
        LanguageResolver $langResolver,
        MandatorySubMiddleware $msub,
        CaptchaService $captcha,
        ProtectionSettingsService $protSettings,
        BotSettingsService $botSettings,
        ConversationStateService $states,
        AdminPanel $adminPanel,
        GroupPanel $groupPanel,
        PrivateHandler $privateHandler,
        PrivateAssistant $assistant,
        AIManager $ai,
        BroadcastService $broadcasts,
        AutoReplyService $autoReplies,
        CommandRegistry $commands
    ) {
        $this->db = $db;
        $this->api = $api;
        $this->auth = $auth;
        $this->callbacks = $callbacks;
        $this->translator = $translator;
        $this->langResolver = $langResolver;
        $this->msub = $msub;
        $this->captcha = $captcha;
        $this->protSettings = $protSettings;
        $this->botSettings = $botSettings;
        $this->states = $states;
        $this->adminPanel = $adminPanel;
        $this->groupPanel = $groupPanel;
        $this->privateHandler = $privateHandler;
        $this->assistant = $assistant;
        $this->ai = $ai;
        $this->broadcasts = $broadcasts;
        $this->autoReplies = $autoReplies;
        $this->commands = $commands;
    }

    public function handle(UpdateContext $ctx): void
    {
        $cbId = $ctx->getCallbackId();
        $data = $ctx->getCallbackData();
        $userId = $ctx->getUserId();
        $msgId = $ctx->getMessageId();
        $chatId = $ctx->getChatId();

        if ($userId === null || $cbId === '' || $data === '') {
            return;
        }
        if ($data === 'noop') {
            $this->api->answerCallbackQuery($cbId);
            return;
        }

        $lang = $ctx->isGroup() && $chatId !== null
            ? $this->langResolver->forGroup($chatId)
            : $this->langResolver->forUser($userId);

        // 1. Group CAPTCHA verification callback (always allowed even before private msub)
        if (str_starts_with($data, 'cap:')) {
            $parts = explode(':', $data, 3);
            if (count($parts) === 3) {
                $res = $this->captcha->verifyCallback($parts[1], $parts[2], $userId, $lang);
                $this->api->answerCallbackQuery($cbId, $res['message'], !$res['ok']);
            }
            return;
        }

        // 2. Mandatory subscription verify button
        if ($data === 'msub:verify') {
            $check = $this->msub->checkUser($userId);
            if ($check['passed']) {
                $this->api->answerCallbackQuery($cbId, $this->translator->get('msub.verified_ok', [], $lang));
                $this->privateHandler->sendStartScreen($userId, $lang, false, $msgId);
            } else {
                $this->api->answerCallbackQuery($cbId, $this->translator->get('msub.still_missing', [], $lang), true);
                if ($msgId !== null) {
                    $this->msub->sendGate($userId, $lang, $check['missing'], $msgId);
                }
            }
            return;
        }

        // 3. Enforce Mandatory Subscription on ALL protected private callbacks
        if ($ctx->isPrivate()) {
            $check = $this->msub->checkUser($userId);
            if (!$check['passed']) {
                $this->api->answerCallbackQuery($cbId, $this->translator->get('msub.still_missing', [], $lang), true);
                if ($msgId !== null) {
                    $this->msub->sendGate($userId, $lang, $check['missing'], $msgId);
                }
                return;
            }
        }

        // 4. Short single-use server-side token callbacks (used by AI Private Assistant confirmation!)
        if (str_starts_with($data, 'tok:')) {
            $token = substr($data, 4);
            $record = $this->callbacks->consume($token, $userId);
            if ($record === null || $msgId === null) {
                $this->api->answerCallbackQuery($cbId, $this->translator->get('common.token_expired', [], $lang), true);
                return;
            }
            $this->api->answerCallbackQuery($cbId);
            $targetChat = (int) ($record['chat_id'] ?? 0);
            if ($record['action'] === 'ai_cfg_pick') {
                $title = (string) ($this->db->scalar("SELECT `title` FROM `groups` WHERE `chat_id` = ?", [$targetChat]) ?: $targetChat);
                $this->assistant->sendConfirmation($userId, $targetChat, $title, $record['payload'], $lang, $msgId);
            } elseif ($record['action'] === 'ai_cfg_apply') {
                $this->assistant->applyConfirmedChange($userId, $targetChat, $record['payload'], $lang, $msgId);
            }
            return;
        }

        // 5. Public private navigation callbacks
        if ($data === 'nav:main' && $msgId !== null) {
            $this->states->clear($userId, $userId);
            $this->api->answerCallbackQuery($cbId);
            $this->privateHandler->sendStartScreen($userId, $lang, false, $msgId);
            return;
        }
        if ($data === 'nav:lang' && $msgId !== null) {
            $this->api->answerCallbackQuery($cbId);
            $kb = InlineKeyboard::make()
                ->row(InlineKeyboard::callback(($lang === 'ar' ? '• ' : '') . 'العربية', 'setlang:ar'))
                ->row(InlineKeyboard::callback(($lang === 'en' ? '• ' : '') . 'English', 'setlang:en'))
                ->row(InlineKeyboard::callback(($lang === 'es' ? '• ' : '') . 'Español', 'setlang:es'))
                ->row(InlineKeyboard::callback(($lang === 'zh' ? '• ' : '') . '简体中文', 'setlang:zh'))
                ->row(InlineKeyboard::callback(($lang === 'ru' ? '• ' : '') . 'Русский', 'setlang:ru'))
                ->backRow($this->translator->get('common.back', [], $lang), 'nav:main');
            $this->api->editMessageText($userId, $msgId, $this->translator->get('lang.pick', [], $lang), $kb->toArray());
            return;
        }
        if (str_starts_with($data, 'setlang:') && $msgId !== null) {
            $newLang = $this->langResolver->setUserLanguage($userId, substr($data, 8));
            $this->commands->syncForUser($userId, $newLang, $this->auth->isBotAdmin($userId));
            $this->api->answerCallbackQuery($cbId, $this->translator->get('lang.saved', [], $newLang));
            $this->privateHandler->sendStartScreen($userId, $newLang, false, $msgId);
            return;
        }
        if ($data === 'nav:help' && $msgId !== null) {
            $this->api->answerCallbackQuery($cbId);
            $kb = InlineKeyboard::make()->backRow($this->translator->get('common.back', [], $lang), 'nav:main');
            $this->api->editMessageText($userId, $msgId, $this->translator->get('help.text', [], $lang), $kb->toArray());
            return;
        }
        if ($data === 'nav:groups' && $msgId !== null) {
            $this->api->answerCallbackQuery($cbId);
            $groups = $this->auth->listManagedGroups($userId);
            $kb = InlineKeyboard::make();
            foreach ($groups as $g) {
                $cid = (int) $g['chat_id'];
                $icon = !empty($g['bot_is_admin']) ? '🛡️' : '⚠️';
                $kb->row(InlineKeyboard::callback("{$icon} " . mb_substr((string) $g['title'], 0, 28), "grp:{$cid}:open"));
            }
            $kb->backRow($this->translator->get('common.back', [], $lang), 'nav:main');
            $txt = $groups !== [] ? $this->translator->get('groups.pick', [], $lang) : $this->translator->get('groups.none_managed', [], $lang);
            $this->api->editMessageText($userId, $msgId, $txt, $kb->toArray());
            return;
        }

        // 6. User-owned AI API key callbacks (isolated strictly to owner_user_id!)
        if ($data === 'nav:aikeys' && $msgId !== null) {
            $this->api->answerCallbackQuery($cbId);
            $menu = $this->privateHandler->userAiKeysMenu($userId, $lang);
            $this->api->editMessageText($userId, $msgId, $menu['text'], $menu['markup']);
            return;
        }
        if (str_starts_with($data, 'aikey_add:') && $msgId !== null) {
            $prov = substr($data, 10);
            $this->states->set($userId, $userId, 'user_add_ai_key', ['provider' => $prov]);
            $this->api->answerCallbackQuery($cbId);
            $this->api->editMessageText($userId, $msgId, $this->translator->get('ai.send_api_key', ['provider' => strtoupper($prov)], $lang), InlineKeyboard::make()->backRow($this->translator->get('common.cancel', [], $lang), 'nav:aikeys')->toArray());
            return;
        }
        if (str_starts_with($data, 'aikey_del:') && $msgId !== null) {
            $this->ai->deleteUserKey($userId, (int) substr($data, 10));
            $this->api->answerCallbackQuery($cbId, $this->translator->get('common.deleted', [], $lang));
            $menu = $this->privateHandler->userAiKeysMenu($userId, $lang);
            $this->api->editMessageText($userId, $msgId, $menu['text'], $menu['markup']);
            return;
        }
        if (str_starts_with($data, 'aikey_def:') && $msgId !== null) {
            $this->ai->setDefaultUserKey($userId, (int) substr($data, 10));
            $this->api->answerCallbackQuery($cbId, $this->translator->get('common.saved', [], $lang));
            $menu = $this->privateHandler->userAiKeysMenu($userId, $lang);
            $this->api->editMessageText($userId, $msgId, $menu['text'], $menu['markup']);
            return;
        }
        if (str_starts_with($data, 'aikey_test:')) {
            $res = $this->ai->testUserKey($userId, (int) substr($data, 11));
            $this->api->answerCallbackQuery($cbId, $res['ok'] ? '✅ OK (' . $res['model'] . ')' : '❌ ' . ($res['error'] ?? 'Failed'), !$res['ok']);
            return;
        }

        // 7. Admin Panel callbacks (STRICT server-side auth on EVERY route!)
        if (str_starts_with($data, 'adm:') && $msgId !== null) {
            $this->handleAdminCallback($cbId, $userId, $msgId, $data, $lang);
            return;
        }

        // 8. Group management & protection toggle callbacks (STRICT per-group auth!)
        if ($msgId !== null && (
            str_starts_with($data, 'grp:') || str_starts_with($data, 'ptog:') ||
            str_starts_with($data, 'capmode:') || str_starts_with($data, 'aitog:') ||
            str_starts_with($data, 'aimode:') || str_starts_with($data, 'aiprov:') ||
            str_starts_with($data, 'aiassign:') || str_starts_with($data, 'grptog:') ||
            str_starts_with($data, 'grplang:') || str_starts_with($data, 'grp_act:') ||
            str_starts_with($data, 'grpar_del:')
        )) {
            $this->handleGroupCallback($cbId, $userId, $msgId, $data, $lang);
            return;
        }

        $this->api->answerCallbackQuery($cbId);
    }

    private function handleAdminCallback(string $cbId, int $userId, int $msgId, string $data, string $lang): void
    {
        if (!$this->auth->isBotAdmin($userId)) {
            $this->api->answerCallbackQuery($cbId, $this->translator->get('common.unauthorized', [], $lang), true);
            return;
        }
        $this->api->answerCallbackQuery($cbId);

        if ($data === 'adm:menu') {
            $s = $this->adminPanel->mainMenu($lang);
            $this->api->editMessageText($userId, $msgId, $s['text'], $s['markup']);
        } elseif ($data === 'adm:stats') {
            $s = $this->adminPanel->statsScreen($lang);
            $this->api->editMessageText($userId, $msgId, $s['text'], $s['markup']);
        } elseif (str_starts_with($data, 'adm:users:')) {
            $s = $this->adminPanel->usersScreen($lang, (int) substr($data, 10));
            $this->api->editMessageText($userId, $msgId, $s['text'], $s['markup']);
        } elseif ($data === 'adm:user_lookup') {
            $this->states->set($userId, $userId, 'admin_user_lookup');
            $this->api->editMessageText($userId, $msgId, $this->translator->get('admin.send_user_id', [], $lang), InlineKeyboard::make()->backRow($this->translator->get('common.cancel', [], $lang), 'adm:users:1')->toArray());
        } elseif (str_starts_with($data, 'adm:user:')) {
            $s = $this->adminPanel->userDetailScreen((int) substr($data, 9), $lang);
            $this->api->editMessageText($userId, $msgId, $s['text'], $s['markup']);
        } elseif (str_starts_with($data, 'adm:user_toggle_ban:')) {
            $tid = (int) substr($data, 20);
            if (!$this->auth->isSuperAdmin($tid)) {
                $this->db->execute("UPDATE `users` SET `is_banned` = IF(`is_banned` = 1, 0, 1) WHERE `telegram_id` = ?", [$tid]);
            }
            $s = $this->adminPanel->userDetailScreen($tid, $lang);
            $this->api->editMessageText($userId, $msgId, $s['text'], $s['markup']);
        } elseif ($data === 'adm:msub') {
            $s = $this->adminPanel->mandatorySubScreen($lang);
            $this->api->editMessageText($userId, $msgId, $s['text'], $s['markup']);
        } elseif (str_starts_with($data, 'adm:msub_add:')) {
            $type = substr($data, 13);
            $this->states->set($userId, $userId, 'admin_add_msub', ['source_type' => $type]);
            $promptKey = $type === 'website' ? 'admin.msub_prompt_web' : 'admin.msub_prompt_chat';
            $this->api->editMessageText($userId, $msgId, $this->translator->get($promptKey, [], $lang), InlineKeyboard::make()->backRow($this->translator->get('common.cancel', [], $lang), 'adm:msub')->toArray());
        } elseif ($data === 'adm:msub_msg') {
            $this->states->set($userId, $userId, 'admin_msub_msg');
            $this->api->editMessageText($userId, $msgId, $this->translator->get('admin.msub_prompt_msg', [], $lang), InlineKeyboard::make()->backRow($this->translator->get('common.cancel', [], $lang), 'adm:msub')->toArray());
        } elseif (str_starts_with($data, 'adm:msub_del:')) {
            $this->db->execute("DELETE FROM `mandatory_subscriptions` WHERE `id` = ?", [(int) substr($data, 13)]);
            $s = $this->adminPanel->mandatorySubScreen($lang);
            $this->api->editMessageText($userId, $msgId, $s['text'], $s['markup']);
        } elseif (str_starts_with($data, 'adm:msub_check:')) {
            $id = (int) substr($data, 15);
            $src = $this->db->fetchOne("SELECT * FROM `mandatory_subscriptions` WHERE `id` = ?", [$id]);
            if ($src !== null && $src['source_type'] !== 'website' && !empty($src['chat_id'])) {
                $verify = ChatResolver::verifyWithTelegram($this->api, ['kind' => 'chat_id', 'identifier' => (int) $src['chat_id'], 'invite_url' => $src['invite_url']]);
                $this->db->execute("UPDATE `mandatory_subscriptions` SET `bot_is_admin` = ?, `is_verified` = ?, `is_active` = ?, `verified_at` = UTC_TIMESTAMP() WHERE `id` = ?", [$verify['ok'] ? 1 : 0, $verify['ok'] ? 1 : 0, $verify['ok'] ? 1 : 0, $id]);
            }
            $s = $this->adminPanel->mandatorySubScreen($lang);
            $this->api->editMessageText($userId, $msgId, $s['text'], $s['markup']);
        } elseif ($data === 'adm:bc') {
            $s = $this->adminPanel->broadcastScreen($lang);
            $this->api->editMessageText($userId, $msgId, $s['text'], $s['markup']);
        } elseif (str_starts_with($data, 'adm:bc_new:')) {
            $this->states->set($userId, $userId, 'admin_broadcast_compose', ['target_type' => substr($data, 11)]);
            $this->api->editMessageText($userId, $msgId, $this->translator->get('admin.bc_compose_prompt', [], $lang), InlineKeyboard::make()->backRow($this->translator->get('common.cancel', [], $lang), 'adm:bc')->toArray());
        } elseif (str_starts_with($data, 'adm:bc_cancel:')) {
            $this->broadcasts->cancel((int) substr($data, 14));
            $s = $this->adminPanel->broadcastScreen($lang);
            $this->api->editMessageText($userId, $msgId, $s['text'], $s['markup']);
        } elseif ($data === 'adm:welcome') {
            $s = $this->adminPanel->welcomeScreenMenu($lang);
            $this->api->editMessageText($userId, $msgId, $s['text'], $s['markup']);
        } elseif ($data === 'adm:w_view') {
            $fid = $this->botSettings->welcomeImageFileId();
            if ($fid !== '') {
                $this->api->sendPhoto($userId, $fid, $this->translator->get('admin.welcome_current_img', [], $lang));
            }
        } elseif ($data === 'adm:w_upload' && $this->auth->isSuperAdmin($userId)) {
            $this->states->set($userId, $userId, 'admin_upload_welcome_img');
            $this->api->editMessageText($userId, $msgId, $this->translator->get('admin.send_valid_photo', [], $lang), InlineKeyboard::make()->backRow($this->translator->get('common.cancel', [], $lang), 'adm:welcome')->toArray());
        } elseif ($data === 'adm:w_toggle' && $this->auth->isSuperAdmin($userId)) {
            $cur = $this->botSettings->welcomeImageEnabled();
            $this->botSettings->set('welcome_image_enabled', !$cur, 'bool', $userId);
            $s = $this->adminPanel->welcomeScreenMenu($lang);
            $this->api->editMessageText($userId, $msgId, $s['text'], $s['markup']);
        } elseif ($data === 'adm:w_remove' && $this->auth->isSuperAdmin($userId)) {
            $this->botSettings->set('welcome_image_file_id', '', 'string', $userId);
            $s = $this->adminPanel->welcomeScreenMenu($lang);
            $this->api->editMessageText($userId, $msgId, $s['text'], $s['markup']);
        } elseif ($data === 'adm:w_restore' && $this->auth->isSuperAdmin($userId)) {
            $this->botSettings->set('welcome_screen_json', [], 'json', $userId);
            $this->botSettings->set('welcome_image_enabled', true, 'bool', $userId);
            $s = $this->adminPanel->welcomeScreenMenu($lang);
            $this->api->editMessageText($userId, $msgId, $s['text'], $s['markup']);
        } elseif ($data === 'adm:w_edit_title' && $this->auth->isSuperAdmin($userId)) {
            $this->states->set($userId, $userId, 'admin_edit_welcome_title');
            $this->api->editMessageText($userId, $msgId, $this->translator->get('admin.send_welcome_title', [], $lang), InlineKeyboard::make()->backRow($this->translator->get('common.cancel', [], $lang), 'adm:welcome')->toArray());
        } elseif ($data === 'adm:w_edit_desc' && $this->auth->isSuperAdmin($userId)) {
            $this->states->set($userId, $userId, 'admin_edit_welcome_desc');
            $this->api->editMessageText($userId, $msgId, $this->translator->get('admin.send_welcome_desc', [], $lang), InlineKeyboard::make()->backRow($this->translator->get('common.cancel', [], $lang), 'adm:welcome')->toArray());
        } elseif ($data === 'adm:devch') {
            $s = $this->adminPanel->devChannelScreen($lang);
            $this->api->editMessageText($userId, $msgId, $s['text'], $s['markup']);
        } elseif ($data === 'adm:devch_toggle' && $this->auth->isSuperAdmin($userId)) {
            $cfg = $this->botSettings->devChannel();
            $cfg['enabled'] = !$cfg['enabled'];
            $this->botSettings->set('dev_channel_json', $cfg, 'json', $userId);
            $s = $this->adminPanel->devChannelScreen($lang);
            $this->api->editMessageText($userId, $msgId, $s['text'], $s['markup']);
        } elseif ($data === 'adm:devch_set' && $this->auth->isSuperAdmin($userId)) {
            $this->states->set($userId, $userId, 'admin_set_devch');
            $this->api->editMessageText($userId, $msgId, $this->translator->get('admin.devch_prompt', [], $lang), InlineKeyboard::make()->backRow($this->translator->get('common.cancel', [], $lang), 'adm:devch')->toArray());
        } elseif ($data === 'adm:devch_remove' && $this->auth->isSuperAdmin($userId)) {
            $cfg = $this->botSettings->devChannel();
            $cfg['enabled'] = false;
            $cfg['url'] = '';
            $this->botSettings->set('dev_channel_json', $cfg, 'json', $userId);
            $s = $this->adminPanel->devChannelScreen($lang);
            $this->api->editMessageText($userId, $msgId, $s['text'], $s['markup']);
        } elseif ($data === 'adm:admins') {
            $s = $this->adminPanel->adminsScreen($lang);
            $this->api->editMessageText($userId, $msgId, $s['text'], $s['markup']);
        } elseif ($data === 'adm:admin_add' && $this->auth->isSuperAdmin($userId)) {
            $this->states->set($userId, $userId, 'admin_add_bot_admin');
            $this->api->editMessageText($userId, $msgId, $this->translator->get('admin.send_user_id', [], $lang), InlineKeyboard::make()->backRow($this->translator->get('common.cancel', [], $lang), 'adm:admins')->toArray());
        } elseif (str_starts_with($data, 'adm:admin_del:') && $this->auth->isSuperAdmin($userId)) {
            $this->db->execute("DELETE FROM `bot_admins` WHERE `user_id` = ? AND `role` = 'delegated_admin'", [(int) substr($data, 14)]);
            $s = $this->adminPanel->adminsScreen($lang);
            $this->api->editMessageText($userId, $msgId, $s['text'], $s['markup']);
        } elseif ($data === 'adm:autoreply') {
            $s = $this->adminPanel->autoRepliesScreen($lang);
            $this->api->editMessageText($userId, $msgId, $s['text'], $s['markup']);
        } elseif ($data === 'adm:ar_add') {
            $this->states->set($userId, $userId, 'admin_ar_add');
            $this->api->editMessageText($userId, $msgId, $this->translator->get('ar.format_hint', [], $lang), InlineKeyboard::make()->backRow($this->translator->get('common.cancel', [], $lang), 'adm:autoreply')->toArray());
        } elseif (str_starts_with($data, 'adm:ar_del:')) {
            $this->autoReplies->deleteRule((int) substr($data, 11), null);
            $s = $this->adminPanel->autoRepliesScreen($lang);
            $this->api->editMessageText($userId, $msgId, $s['text'], $s['markup']);
        } elseif ($data === 'adm:settings') {
            $s = $this->adminPanel->globalSettingsScreen($lang);
            $this->api->editMessageText($userId, $msgId, $s['text'], $s['markup']);
        } elseif ($data === 'adm:logs') {
            $s = $this->adminPanel->logsScreen($lang);
            $this->api->editMessageText($userId, $msgId, $s['text'], $s['markup']);
        } elseif ($data === 'adm:errors') {
            $s = $this->adminPanel->errorsScreen($lang);
            $this->api->editMessageText($userId, $msgId, $s['text'], $s['markup']);
        } elseif ($data === 'adm:toggle:maint' && $this->auth->isSuperAdmin($userId)) {
            $this->botSettings->set('maintenance_mode', !$this->botSettings->isMaintenance(), 'bool', $userId);
            $s = $this->adminPanel->mainMenu($lang);
            $this->api->editMessageText($userId, $msgId, $s['text'], $s['markup']);
        } elseif ($data === 'adm:toggle:msub') {
            $this->botSettings->set('mandatory_sub_enabled', !(bool) $this->botSettings->get('mandatory_sub_enabled', false), 'bool', $userId);
            $s = $this->adminPanel->mandatorySubScreen($lang);
            $this->api->editMessageText($userId, $msgId, $s['text'], $s['markup']);
        }
    }

    private function handleGroupCallback(string $cbId, int $userId, int $msgId, string $data, string $lang): void
    {
        $parts = explode(':', $data);
        $prefix = $parts[0];
        $chatId = isset($parts[1]) ? (int) $parts[1] : 0;

        if ($chatId >= 0 || !$this->auth->canEditGroupSettings($chatId, $userId)) {
            $this->api->answerCallbackQuery($cbId, $this->translator->get('common.unauthorized', [], $lang), true);
            return;
        }
        $this->api->answerCallbackQuery($cbId);

        if ($prefix === 'grp') {
            $view = $parts[2] ?? 'open';
            $screen = match ($view) {
                'prot' => $this->groupPanel->protectionHub($chatId, $lang),
                'p' => match ($parts[3] ?? 'advanced') {
                    'media' => $this->groupPanel->mediaMenu($chatId, $lang),
                    'links' => $this->groupPanel->linksMenu($chatId, $lang),
                    'captcha' => $this->groupPanel->captchaMenu($chatId, $lang),
                    default => $this->groupPanel->simpleModuleMenu($chatId, $parts[3] ?? 'advanced', $lang),
                },
                'ai' => $this->groupPanel->aiMenu($chatId, $userId, $lang),
                'welcome' => $this->groupPanel->welcomeMenu($chatId, $lang),
                'ar' => $this->groupPanel->autoReplyMenu($chatId, $lang),
                'lang' => $this->groupPanel->groupLangMenu($chatId, $lang),
                'stats' => $this->groupPanel->groupOverview($chatId, $lang),
                default => $this->groupPanel->groupOverview($chatId, $lang),
            };
            $this->api->editMessageText($userId, $msgId, $screen['text'], $screen['markup']);
            return;
        }

        if ($prefix === 'ptog' && count($parts) >= 5) {
            $tableMap = ['p' => 'protection', 'm' => 'media', 'l' => 'links', 'c' => 'captcha'];
            $table = $tableMap[$parts[2]] ?? 'protection';
            $col = $parts[3];
            $screenKey = $parts[4];
            $this->protSettings->toggle($chatId, $table, $col);
            $screen = match ($screenKey) {
                'media' => $this->groupPanel->mediaMenu($chatId, $lang),
                'links' => $this->groupPanel->linksMenu($chatId, $lang),
                'captcha' => $this->groupPanel->captchaMenu($chatId, $lang),
                default => $this->groupPanel->simpleModuleMenu($chatId, $screenKey, $lang),
            };
            $this->api->editMessageText($userId, $msgId, $screen['text'], $screen['markup']);
            return;
        }

        if ($prefix === 'capmode' && isset($parts[2])) {
            $this->protSettings->updateCaptchaField($chatId, 'mode', $parts[2]);
            $screen = $this->groupPanel->captchaMenu($chatId, $lang);
            $this->api->editMessageText($userId, $msgId, $screen['text'], $screen['markup']);
            return;
        }

        if ($prefix === 'aitog' && isset($parts[2])) {
            $field = $parts[2];
            if ($field === 'social') {
                $this->db->execute("INSERT IGNORE INTO `ai_interaction_settings` (`chat_id`) VALUES (?)", [$chatId]);
                $this->db->execute("UPDATE `ai_interaction_settings` SET `enabled` = IF(`enabled` = 1, 0, 1) WHERE `chat_id` = ?", [$chatId]);
            } elseif (in_array($field, ['enabled', 'delete_target_message', 'delete_mod_command'], true)) {
                $this->db->execute("INSERT IGNORE INTO `ai_settings` (`chat_id`) VALUES (?)", [$chatId]);
                $this->db->execute("UPDATE `ai_settings` SET `{$field}` = IF(`{$field}` = 1, 0, 1) WHERE `chat_id` = ?", [$chatId]);
            }
            $screen = $this->groupPanel->aiMenu($chatId, $userId, $lang);
            $this->api->editMessageText($userId, $msgId, $screen['text'], $screen['markup']);
            return;
        }

        if ($prefix === 'aimode' && isset($parts[2]) && in_array($parts[2], ['autonomous', 'admin_only', 'selected_mods', 'hybrid'], true)) {
            $this->db->execute("UPDATE `ai_settings` SET `mode` = ? WHERE `chat_id` = ?", [$parts[2], $chatId]);
            $screen = $this->groupPanel->aiMenu($chatId, $userId, $lang);
            $this->api->editMessageText($userId, $msgId, $screen['text'], $screen['markup']);
            return;
        }

        if ($prefix === 'aiprov' && isset($parts[2]) && in_array($parts[2], ['gemini', 'groq', 'openrouter'], true)) {
            $this->db->execute("UPDATE `ai_settings` SET `provider_code` = ? WHERE `chat_id` = ?", [$parts[2], $chatId]);
            $screen = $this->groupPanel->aiMenu($chatId, $userId, $lang);
            $this->api->editMessageText($userId, $msgId, $screen['text'], $screen['markup']);
            return;
        }

        if ($prefix === 'aiassign') {
            $this->db->execute("UPDATE `ai_settings` SET `key_owner_user_id` = ? WHERE `chat_id` = ?", [$userId, $chatId]);
            $screen = $this->groupPanel->aiMenu($chatId, $userId, $lang);
            $this->api->editMessageText($userId, $msgId, $screen['text'], $screen['markup']);
            return;
        }

        if ($prefix === 'grplang' && isset($parts[2])) {
            $this->langResolver->setGroupLanguage($chatId, $parts[2]);
            $screen = $this->groupPanel->groupLangMenu($chatId, $lang);
            $this->api->editMessageText($userId, $msgId, $screen['text'], $screen['markup']);
            return;
        }

        if ($prefix === 'grptog' && isset($parts[2])) {
            match ($parts[2]) {
                'welcome' => $this->db->execute("UPDATE `welcome_settings` SET `enabled` = IF(`enabled` = 1, 0, 1) WHERE `chat_id` = ?", [$chatId]),
                'goodbye' => $this->db->execute("UPDATE `goodbye_settings` SET `enabled` = IF(`enabled` = 1, 0, 1) WHERE `chat_id` = ?", [$chatId]),
                'autoreply' => $this->db->execute("UPDATE `group_settings` SET `auto_replies_enabled` = IF(`auto_replies_enabled` = 1, 0, 1) WHERE `chat_id` = ?", [$chatId]),
                default => null,
            };
            $screen = $parts[2] === 'autoreply'
                ? $this->groupPanel->autoReplyMenu($chatId, $lang)
                : $this->groupPanel->welcomeMenu($chatId, $lang);
            $this->api->editMessageText($userId, $msgId, $screen['text'], $screen['markup']);
            return;
        }

        if ($prefix === 'grpar_del' && isset($parts[2])) {
            $this->autoReplies->deleteRule((int) $parts[2], $chatId);
            $screen = $this->groupPanel->autoReplyMenu($chatId, $lang);
            $this->api->editMessageText($userId, $msgId, $screen['text'], $screen['markup']);
            return;
        }

        if ($prefix === 'grp_act' && isset($parts[2])) {
            $act = $parts[2];
            $stateMap = [
                'banword_add' => ['grp_add_banword', 'prof.prompt_add_word', "grp:{$chatId}:p:profanity"],
                'allowword_add' => ['grp_add_allowword', 'prof.prompt_add_allow', "grp:{$chatId}:p:profanity"],
                'ar_add' => ['grp_ar_add', 'ar.format_hint', "grp:{$chatId}:ar"],
                'welcome_text' => ['grp_welcome_text', 'welcome.prompt_text', "grp:{$chatId}:welcome"],
                'goodbye_text' => ['grp_goodbye_text', 'welcome.prompt_goodbye', "grp:{$chatId}:welcome"],
            ];
            if (isset($stateMap[$act])) {
                [$st, $promptKey, $back] = $stateMap[$act];
                $this->states->set($userId, $userId, $st, ['chat_id' => $chatId]);
                $this->api->editMessageText($userId, $msgId, $this->translator->get($promptKey, [], $lang), InlineKeyboard::make()->backRow($this->translator->get('common.cancel', [], $lang), $back)->toArray());
            }
        }
    }
}
