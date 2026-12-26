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
 * Central callback_query router:
 * - Guaranteed answerCallbackQuery (try/catch/finally) so no button ever hangs!
 * - Uses BotApi::smartEdit() everywhere so navigating away from /start photo screen never fails!
 * - Clear explicit toggle feedback ("تم تفعيل {name} ✅" / "تم تعطيل {name} ❎")
 * - Strict server-side authorization and Mandatory Subscription enforcement (including websites)
 * - Dynamic AI model picker / tester callbacks for Gemini, Groq, and OpenRouter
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

    private bool $cbAnswered = false;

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

        $this->cbAnswered = false;
        $lang = $ctx->isGroup() && $chatId !== null
            ? $this->langResolver->forGroup($chatId)
            : $this->langResolver->forUser($userId);

        try {
            if ($data === 'noop') {
                $this->answerOnce($cbId);
                return;
            }

            // 1. Group CAPTCHA verification callback (always allowed even before private msub)
            if (str_starts_with($data, 'cap:')) {
                $parts = explode(':', $data, 3);
                if (count($parts) === 3) {
                    $res = $this->captcha->verifyCallback($parts[1], $parts[2], $userId, $lang);
                    $this->answerOnce($cbId, $res['message'], !$res['ok']);
                }
                return;
            }

            // 2. Mandatory subscription website acknowledgment button
            if (str_starts_with($data, 'msub:ack:')) {
                $subId = (int) substr($data, 9);
                $ok = $this->msub->acknowledgeWebsite($userId, $subId);
                $check = $this->msub->checkUser($userId);
                if ($check['passed']) {
                    $this->answerOnce($cbId, $this->translator->get('msub.verified_ok', [], $lang));
                    $this->privateHandler->sendStartScreen($userId, $lang, false, $msgId);
                } else {
                    $this->answerOnce($cbId, $this->translator->get($ok ? 'msub.ack_web_done' : 'common.not_found', [], $lang));
                    if ($msgId !== null) {
                        $this->msub->sendGate($userId, $lang, $check['missing'], $msgId);
                    }
                }
                return;
            }

            // 3. Mandatory subscription verify button
            if ($data === 'msub:verify') {
                $check = $this->msub->checkUser($userId);
                if ($check['passed']) {
                    $this->answerOnce($cbId, $this->translator->get('msub.verified_ok', [], $lang));
                    $this->privateHandler->sendStartScreen($userId, $lang, false, $msgId);
                } else {
                    $this->answerOnce($cbId, $this->translator->get('msub.still_missing', [], $lang), true);
                    if ($msgId !== null) {
                        $this->msub->sendGate($userId, $lang, $check['missing'], $msgId);
                    }
                }
                return;
            }

            // 4. Enforce Mandatory Subscription on ALL protected private callbacks
            if ($ctx->isPrivate()) {
                $check = $this->msub->checkUser($userId);
                if (!$check['passed']) {
                    $this->answerOnce($cbId, $this->translator->get('msub.still_missing', [], $lang), true);
                    if ($msgId !== null) {
                        $this->msub->sendGate($userId, $lang, $check['missing'], $msgId);
                    }
                    return;
                }
            }

            // 5. Short single-use server-side token callbacks (used by AI Private Assistant confirmation!)
            if (str_starts_with($data, 'tok:')) {
                $token = substr($data, 4);
                $record = $this->callbacks->consume($token, $userId);
                if ($record === null || $msgId === null) {
                    $this->answerOnce($cbId, $this->translator->get('common.token_expired', [], $lang), true);
                    return;
                }
                $this->answerOnce($cbId);
                $targetChat = (int) ($record['chat_id'] ?? 0);
                if ($record['action'] === 'ai_cfg_pick') {
                    $title = (string) ($this->db->scalar("SELECT `title` FROM `groups` WHERE `chat_id` = ?", [$targetChat]) ?: $targetChat);
                    $this->assistant->sendConfirmation($userId, $targetChat, $title, $record['payload'], $lang, $msgId);
                } elseif ($record['action'] === 'ai_cfg_apply') {
                    $this->assistant->applyConfirmedChange($userId, $targetChat, $record['payload'], $lang, $msgId);
                }
                return;
            }

            // 6. Public private navigation callbacks
            if ($data === 'nav:main' && $msgId !== null) {
                $this->states->clear($userId, $userId);
                $this->answerOnce($cbId);
                $this->privateHandler->sendStartScreen($userId, $lang, false, $msgId);
                return;
            }
            if ($data === 'nav:lang' && $msgId !== null) {
                $this->answerOnce($cbId);
                $kb = InlineKeyboard::make()
                    ->row(
                        InlineKeyboard::callback(($lang === 'ar' ? '✅ ' : '▫️ ') . 'العربية', 'setlang:ar'),
                        InlineKeyboard::callback(($lang === 'en' ? '✅ ' : '▫️ ') . 'English', 'setlang:en')
                    )
                    ->row(
                        InlineKeyboard::callback(($lang === 'es' ? '✅ ' : '▫️ ') . 'Español', 'setlang:es'),
                        InlineKeyboard::callback(($lang === 'zh' ? '✅ ' : '▫️ ') . '简体中文', 'setlang:zh')
                    )
                    ->row(InlineKeyboard::callback(($lang === 'ru' ? '✅ ' : '▫️ ') . 'Русский', 'setlang:ru'))
                    ->backRow($this->translator->get('common.back', [], $lang), 'nav:main');
                $this->api->smartEdit($userId, $msgId, $this->translator->get('lang.pick', [], $lang), $kb->toArray());
                return;
            }
            if (str_starts_with($data, 'setlang:') && $msgId !== null) {
                $newLang = $this->langResolver->setUserLanguage($userId, substr($data, 8));
                $this->commands->syncForUser($userId, $newLang, $this->auth->isBotAdmin($userId));
                $this->answerOnce($cbId, $this->translator->get('lang.saved', [], $newLang));
                $this->privateHandler->sendStartScreen($userId, $newLang, false, $msgId);
                return;
            }
            if ($data === 'nav:help' && $msgId !== null) {
                $this->answerOnce($cbId);
                $kb = InlineKeyboard::make()->backRow($this->translator->get('common.back', [], $lang), 'nav:main');
                $this->api->smartEdit($userId, $msgId, $this->translator->get('help.text', [], $lang), $kb->toArray());
                return;
            }
            if ($data === 'nav:groups' && $msgId !== null) {
                $this->states->clear($userId, $userId);
                $this->answerOnce($cbId);
                $menu = $this->privateHandler->buildGroupsMenu($userId, $lang);
                $this->api->smartEdit($userId, $msgId, $menu['text'], $menu['markup']);
                return;
            }
            if ($data === 'nav:grp_link' && $msgId !== null) {
                $this->states->set($userId, $userId, 'user_link_group');
                $this->answerOnce($cbId);
                $kb = InlineKeyboard::make()->backRow($this->translator->get('common.cancel', [], $lang), 'nav:groups');
                $this->api->smartEdit($userId, $msgId, $this->translator->get('groups.link_prompt', [], $lang), $kb->toArray());
                return;
            }

            // 7. User-owned AI API key & dynamic model selection callbacks (isolated strictly to owner_user_id!)
            if ($data === 'nav:aikeys' && $msgId !== null) {
                $this->states->clear($userId, $userId);
                $this->answerOnce($cbId);
                $menu = $this->privateHandler->userAiKeysMenu($userId, $lang);
                $this->api->smartEdit($userId, $msgId, $menu['text'], $menu['markup']);
                return;
            }
            if (str_starts_with($data, 'aikey_add:') && $msgId !== null) {
                $prov = substr($data, 10);
                $this->states->set($userId, $userId, 'user_add_ai_key', ['provider' => $prov]);
                $this->answerOnce($cbId);
                $this->api->smartEdit(
                    $userId,
                    $msgId,
                    $this->translator->get('ai.send_api_key', ['provider' => strtoupper($prov)], $lang),
                    InlineKeyboard::make()->backRow($this->translator->get('common.cancel', [], $lang), 'nav:aikeys')->toArray()
                );
                return;
            }
            if (str_starts_with($data, 'aikey_del:') && $msgId !== null) {
                $this->ai->deleteUserKey($userId, (int) substr($data, 10));
                $this->answerOnce($cbId, $this->translator->get('common.deleted', [], $lang));
                $menu = $this->privateHandler->userAiKeysMenu($userId, $lang);
                $this->api->smartEdit($userId, $msgId, $menu['text'], $menu['markup']);
                return;
            }
            if (str_starts_with($data, 'aikey_def:') && $msgId !== null) {
                $this->ai->setDefaultUserKey($userId, (int) substr($data, 10));
                $this->answerOnce($cbId, $this->translator->get('common.saved', [], $lang));
                $menu = $this->privateHandler->userAiKeysMenu($userId, $lang);
                $this->api->smartEdit($userId, $msgId, $menu['text'], $menu['markup']);
                return;
            }
            if (str_starts_with($data, 'aikey_test:')) {
                $res = $this->ai->testUserKey($userId, (int) substr($data, 11));
                $txt = $res['ok']
                    ? '✅ ' . $res['model'] . ' (' . $res['latency_ms'] . 'ms)'
                    : '❌ ' . mb_substr((string) ($res['error'] ?? 'Failed'), 0, 150);
                $this->answerOnce($cbId, $txt, !$res['ok']);
                if ($msgId !== null) {
                    $menu = $this->privateHandler->userAiKeysMenu($userId, $lang);
                    $this->api->smartEdit($userId, $msgId, $menu['text'], $menu['markup']);
                }
                return;
            }
            if (str_starts_with($data, 'aikey_mod:') && $msgId !== null) {
                $keyId = (int) substr($data, 10);
                $listRes = $this->ai->listModelsForKey($userId, $keyId);
                if (!$listRes['ok'] || $listRes['models'] === []) {
                    $this->states->set($userId, $userId, 'user_custom_ai_model', [
                        'provider' => $listRes['provider'],
                        'mode' => 'edit',
                        'key_id' => $keyId,
                        'current_model' => $listRes['current_model'],
                        'models' => [],
                    ], 900);
                    $this->answerOnce($cbId, $this->translator->get('ai.btn_custom_model', [], $lang));
                    $errMsg = $this->translator->get('ai.models_fetch_fail', [
                        'provider' => strtoupper($listRes['provider']),
                        'error' => Translator::esc(mb_substr((string) ($listRes['error'] ?? 'Unknown error'), 0, 220)),
                    ], $lang);
                    $this->api->smartEdit($userId, $msgId, $errMsg, InlineKeyboard::make()->backRow($this->translator->get('common.cancel', [], $lang), 'aimod_cancel')->toArray());
                    return;
                }
                $this->states->set($userId, $userId, 'user_pick_ai_model', [
                    'provider' => $listRes['provider'],
                    'mode' => 'edit',
                    'key_id' => $keyId,
                    'current_model' => $listRes['current_model'],
                    'models' => $listRes['models'],
                ], 900);
                $this->answerOnce($cbId);
                $screen = $this->privateHandler->buildModelPickerScreen($listRes['provider'], $listRes['models'], 1, $lang, 'edit', $listRes['current_model']);
                $this->api->smartEdit($userId, $msgId, $screen['text'], $screen['markup']);
                return;
            }
            if ($data === 'aimod_cancel' && $msgId !== null) {
                $this->states->clear($userId, $userId);
                $this->answerOnce($cbId);
                $menu = $this->privateHandler->userAiKeysMenu($userId, $lang);
                $this->api->smartEdit($userId, $msgId, $menu['text'], $menu['markup']);
                return;
            }
            if ($data === 'aimod_cust' && $msgId !== null) {
                $st = $this->states->get($userId, $userId);
                if ($st === null) {
                    $this->answerOnce($cbId, $this->translator->get('common.token_expired', [], $lang), true);
                    return;
                }
                $this->states->set($userId, $userId, 'user_custom_ai_model', $st['payload'], 900);
                $this->answerOnce($cbId);
                $this->api->smartEdit($userId, $msgId, $this->translator->get('ai.prompt_custom_model', [], $lang), InlineKeyboard::make()->backRow($this->translator->get('common.cancel', [], $lang), 'aimod_cancel')->toArray());
                return;
            }
            if (str_starts_with($data, 'aimod_pg:') && $msgId !== null) {
                $st = $this->states->get($userId, $userId);
                if ($st === null) {
                    $this->answerOnce($cbId, $this->translator->get('common.token_expired', [], $lang), true);
                    return;
                }
                $page = max(1, (int) substr($data, 9));
                $p = $st['payload'];
                $models = is_array($p['models'] ?? null) ? array_values($p['models']) : [];
                $this->answerOnce($cbId);
                $screen = $this->privateHandler->buildModelPickerScreen(
                    (string) ($p['provider'] ?? 'gemini'),
                    $models,
                    $page,
                    $lang,
                    (string) ($p['mode'] ?? 'add'),
                    isset($p['current_model']) ? (string) $p['current_model'] : null
                );
                $this->api->smartEdit($userId, $msgId, $screen['text'], $screen['markup']);
                return;
            }
            if (str_starts_with($data, 'aimod_pk:') && $msgId !== null) {
                $st = $this->states->get($userId, $userId);
                if ($st === null) {
                    $this->answerOnce($cbId, $this->translator->get('common.token_expired', [], $lang), true);
                    return;
                }
                $idx = (int) substr($data, 9);
                $models = is_array($st['payload']['models'] ?? null) ? $st['payload']['models'] : [];
                if (!isset($models[$idx])) {
                    $this->answerOnce($cbId, $this->translator->get('common.not_found', [], $lang), true);
                    return;
                }
                $this->answerOnce($cbId, $this->translator->get('ai.testing_model', [], $lang));
                $this->privateHandler->testAndApplySelectedModel($userId, (string) $models[$idx], $lang, $msgId);
                return;
            }
            if ($data === 'aimod_save_any' && $msgId !== null) {
                $st = $this->states->get($userId, $userId);
                if ($st === null || empty($st['payload']['enc']) || empty($st['payload']['selected_model'])) {
                    $this->answerOnce($cbId, $this->translator->get('common.token_expired', [], $lang), true);
                    return;
                }
                try {
                    $plainKey = $this->ai->decryptDraft($st['payload']['enc']);
                    $provider = (string) ($st['payload']['provider'] ?? 'gemini');
                    $model = (string) $st['payload']['selected_model'];
                    $saved = $this->ai->saveVerifiedUserKey($userId, $provider, $plainKey, $model, 0);
                    $this->states->clear($userId, $userId);
                    if ($saved['ok']) {
                        $this->answerOnce($cbId, $this->translator->get('common.saved', [], $lang));
                        $menu = $this->privateHandler->userAiKeysMenu($userId, $lang);
                        $this->api->smartEdit($userId, $msgId, $menu['text'], $menu['markup']);
                    } else {
                        $this->answerOnce($cbId, (string) ($saved['error'] ?? 'Error'), true);
                    }
                } catch (\Throwable) {
                    $this->states->clear($userId, $userId);
                    $this->answerOnce($cbId, $this->translator->get('common.token_expired', [], $lang), true);
                }
                return;
            }

            // 8. Admin Panel callbacks (STRICT server-side auth on EVERY route!)
            if (str_starts_with($data, 'adm:') && $msgId !== null) {
                $this->handleAdminCallback($cbId, $userId, $msgId, $data, $lang);
                return;
            }

            // 9. Group management & protection toggle callbacks (STRICT per-group auth!)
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

            $this->answerOnce($cbId);
        } catch (\Throwable) {
            // Never let a Telegram button spinner hang on an unexpected exception
            $this->answerOnce($cbId, $this->translator->get('common.token_expired', [], $lang), true);
        } finally {
            if (!$this->cbAnswered) {
                $this->answerOnce($cbId);
            }
        }
    }

    private function handleAdminCallback(string $cbId, int $userId, int $msgId, string $data, string $lang): void
    {
        if (!$this->auth->isBotAdmin($userId)) {
            $this->answerOnce($cbId, $this->translator->get('common.unauthorized', [], $lang), true);
            return;
        }

        if ($data === 'adm:menu') {
            $this->states->clear($userId, $userId);
            $this->answerOnce($cbId);
            $s = $this->adminPanel->mainMenu($lang);
            $this->api->smartEdit($userId, $msgId, $s['text'], $s['markup']);
        } elseif ($data === 'adm:stats') {
            $this->answerOnce($cbId);
            $s = $this->adminPanel->statsScreen($lang);
            $this->api->smartEdit($userId, $msgId, $s['text'], $s['markup']);
        } elseif (str_starts_with($data, 'adm:users:')) {
            $this->answerOnce($cbId);
            $s = $this->adminPanel->usersScreen($lang, (int) substr($data, 10));
            $this->api->smartEdit($userId, $msgId, $s['text'], $s['markup']);
        } elseif ($data === 'adm:user_lookup') {
            $this->states->set($userId, $userId, 'admin_user_lookup');
            $this->answerOnce($cbId);
            $this->api->smartEdit($userId, $msgId, $this->translator->get('admin.send_user_id', [], $lang), InlineKeyboard::make()->backRow($this->translator->get('common.cancel', [], $lang), 'adm:users:1')->toArray());
        } elseif (str_starts_with($data, 'adm:user:')) {
            $this->answerOnce($cbId);
            $s = $this->adminPanel->userDetailScreen((int) substr($data, 9), $lang);
            $this->api->smartEdit($userId, $msgId, $s['text'], $s['markup']);
        } elseif (str_starts_with($data, 'adm:user_toggle_ban:')) {
            $tid = (int) substr($data, 20);
            if ($this->auth->isSuperAdmin($tid)) {
                $this->answerOnce($cbId, $this->translator->get('common.unauthorized', [], $lang), true);
            } else {
                $this->db->execute("UPDATE `users` SET `is_banned` = IF(`is_banned` = 1, 0, 1) WHERE `telegram_id` = ?", [$tid]);
                $isBanned = !empty($this->db->scalar("SELECT `is_banned` FROM `users` WHERE `telegram_id` = ?", [$tid]));
                $this->answerOnce($cbId, $this->toggleFeedback($this->translator->get('admin.btn_ban_user', [], $lang), $isBanned, $lang));
            }
            $s = $this->adminPanel->userDetailScreen($tid, $lang);
            $this->api->smartEdit($userId, $msgId, $s['text'], $s['markup']);
        } elseif ($data === 'adm:msub') {
            $this->states->clear($userId, $userId);
            $this->answerOnce($cbId);
            $s = $this->adminPanel->mandatorySubScreen($lang);
            $this->api->smartEdit($userId, $msgId, $s['text'], $s['markup']);
        } elseif (str_starts_with($data, 'adm:msub_add:')) {
            $type = substr($data, 13);
            $this->states->set($userId, $userId, 'admin_add_msub', ['source_type' => $type]);
            $this->answerOnce($cbId);
            $promptKey = $type === 'website' ? 'admin.msub_prompt_web' : 'admin.msub_prompt_chat';
            $this->api->smartEdit($userId, $msgId, $this->translator->get($promptKey, [], $lang), InlineKeyboard::make()->backRow($this->translator->get('common.cancel', [], $lang), 'adm:msub')->toArray());
        } elseif ($data === 'adm:msub_msg') {
            $this->states->set($userId, $userId, 'admin_msub_msg');
            $this->answerOnce($cbId);
            $this->api->smartEdit($userId, $msgId, $this->translator->get('admin.msub_prompt_msg', [], $lang), InlineKeyboard::make()->backRow($this->translator->get('common.cancel', [], $lang), 'adm:msub')->toArray());
        } elseif (str_starts_with($data, 'adm:msub_del:')) {
            $this->db->execute("DELETE FROM `mandatory_subscriptions` WHERE `id` = ?", [(int) substr($data, 13)]);
            $this->answerOnce($cbId, $this->translator->get('common.deleted', [], $lang));
            $s = $this->adminPanel->mandatorySubScreen($lang);
            $this->api->smartEdit($userId, $msgId, $s['text'], $s['markup']);
        } elseif (str_starts_with($data, 'adm:msub_check:')) {
            $id = (int) substr($data, 15);
            $src = $this->db->fetchOne("SELECT * FROM `mandatory_subscriptions` WHERE `id` = ?", [$id]);
            if ($src !== null && $src['source_type'] !== 'website' && !empty($src['chat_id'])) {
                $verify = ChatResolver::verifyWithTelegram($this->api, ['kind' => 'chat_id', 'identifier' => (int) $src['chat_id'], 'invite_url' => $src['invite_url']]);
                $this->db->execute("UPDATE `mandatory_subscriptions` SET `bot_is_admin` = ?, `is_verified` = ?, `is_active` = ?, `verified_at` = UTC_TIMESTAMP() WHERE `id` = ?", [$verify['ok'] ? 1 : 0, $verify['ok'] ? 1 : 0, $verify['ok'] ? 1 : 0, $id]);
                $this->answerOnce($cbId, $verify['ok'] ? $this->translator->get('msub.verified_ok', [], $lang) : $this->translator->get('admin.msub_err_not_admin', [], $lang), !$verify['ok']);
            } else {
                $this->answerOnce($cbId, $this->translator->get('common.saved', [], $lang));
            }
            $s = $this->adminPanel->mandatorySubScreen($lang);
            $this->api->smartEdit($userId, $msgId, $s['text'], $s['markup']);
        } elseif ($data === 'adm:bc') {
            $this->answerOnce($cbId);
            $s = $this->adminPanel->broadcastScreen($lang);
            $this->api->smartEdit($userId, $msgId, $s['text'], $s['markup']);
        } elseif (str_starts_with($data, 'adm:bc_new:')) {
            $this->states->set($userId, $userId, 'admin_broadcast_compose', ['target_type' => substr($data, 11)]);
            $this->answerOnce($cbId);
            $this->api->smartEdit($userId, $msgId, $this->translator->get('admin.bc_compose_prompt', [], $lang), InlineKeyboard::make()->backRow($this->translator->get('common.cancel', [], $lang), 'adm:bc')->toArray());
        } elseif (str_starts_with($data, 'adm:bc_cancel:')) {
            $this->broadcasts->cancel((int) substr($data, 14));
            $this->answerOnce($cbId, $this->translator->get('common.deleted', [], $lang));
            $s = $this->adminPanel->broadcastScreen($lang);
            $this->api->smartEdit($userId, $msgId, $s['text'], $s['markup']);
        } elseif ($data === 'adm:welcome') {
            $this->answerOnce($cbId);
            $s = $this->adminPanel->welcomeScreenMenu($lang);
            $this->api->smartEdit($userId, $msgId, $s['text'], $s['markup']);
        } elseif ($data === 'adm:w_view') {
            $fid = $this->botSettings->welcomeImageFileId();
            if ($fid !== '') {
                $this->answerOnce($cbId);
                $this->api->sendPhoto($userId, $fid, $this->translator->get('admin.welcome_current_img', [], $lang));
            } else {
                $this->answerOnce($cbId, $this->translator->get('common.not_found', [], $lang), true);
            }
        } elseif ($data === 'adm:w_upload' && $this->auth->isSuperAdmin($userId)) {
            $this->states->set($userId, $userId, 'admin_upload_welcome_img');
            $this->answerOnce($cbId);
            $this->api->smartEdit($userId, $msgId, $this->translator->get('admin.send_valid_photo', [], $lang), InlineKeyboard::make()->backRow($this->translator->get('common.cancel', [], $lang), 'adm:welcome')->toArray());
        } elseif ($data === 'adm:w_toggle' && $this->auth->isSuperAdmin($userId)) {
            $next = !$this->botSettings->welcomeImageEnabled();
            $this->botSettings->set('welcome_image_enabled', $next, 'bool', $userId);
            $this->answerOnce($cbId, $this->toggleFeedback($this->translator->get('admin.btn_w_toggle_img', [], $lang), $next, $lang));
            $s = $this->adminPanel->welcomeScreenMenu($lang);
            $this->api->smartEdit($userId, $msgId, $s['text'], $s['markup']);
        } elseif ($data === 'adm:w_remove' && $this->auth->isSuperAdmin($userId)) {
            $this->botSettings->set('welcome_image_file_id', '', 'string', $userId);
            $this->answerOnce($cbId, $this->translator->get('common.deleted', [], $lang));
            $s = $this->adminPanel->welcomeScreenMenu($lang);
            $this->api->smartEdit($userId, $msgId, $s['text'], $s['markup']);
        } elseif ($data === 'adm:w_restore' && $this->auth->isSuperAdmin($userId)) {
            $this->botSettings->set('welcome_screen_json', [], 'json', $userId);
            $this->botSettings->set('welcome_image_enabled', true, 'bool', $userId);
            $this->answerOnce($cbId, $this->translator->get('common.saved', [], $lang));
            $s = $this->adminPanel->welcomeScreenMenu($lang);
            $this->api->smartEdit($userId, $msgId, $s['text'], $s['markup']);
        } elseif ($data === 'adm:w_edit_title' && $this->auth->isSuperAdmin($userId)) {
            $this->states->set($userId, $userId, 'admin_edit_welcome_title');
            $this->answerOnce($cbId);
            $this->api->smartEdit($userId, $msgId, $this->translator->get('admin.send_welcome_title', [], $lang), InlineKeyboard::make()->backRow($this->translator->get('common.cancel', [], $lang), 'adm:welcome')->toArray());
        } elseif ($data === 'adm:w_edit_desc' && $this->auth->isSuperAdmin($userId)) {
            $this->states->set($userId, $userId, 'admin_edit_welcome_desc');
            $this->answerOnce($cbId);
            $this->api->smartEdit($userId, $msgId, $this->translator->get('admin.send_welcome_desc', [], $lang), InlineKeyboard::make()->backRow($this->translator->get('common.cancel', [], $lang), 'adm:welcome')->toArray());
        } elseif ($data === 'adm:devch') {
            $this->answerOnce($cbId);
            $s = $this->adminPanel->devChannelScreen($lang);
            $this->api->smartEdit($userId, $msgId, $s['text'], $s['markup']);
        } elseif ($data === 'adm:devch_toggle' && $this->auth->isSuperAdmin($userId)) {
            $cfg = $this->botSettings->devChannel();
            $cfg['enabled'] = !$cfg['enabled'];
            $this->botSettings->set('dev_channel_json', $cfg, 'json', $userId);
            $this->answerOnce($cbId, $this->toggleFeedback($this->translator->get('admin.btn_devch_toggle', [], $lang), $cfg['enabled'], $lang));
            $s = $this->adminPanel->devChannelScreen($lang);
            $this->api->smartEdit($userId, $msgId, $s['text'], $s['markup']);
        } elseif ($data === 'adm:devch_set' && $this->auth->isSuperAdmin($userId)) {
            $this->states->set($userId, $userId, 'admin_set_devch');
            $this->answerOnce($cbId);
            $this->api->smartEdit($userId, $msgId, $this->translator->get('admin.devch_prompt', [], $lang), InlineKeyboard::make()->backRow($this->translator->get('common.cancel', [], $lang), 'adm:devch')->toArray());
        } elseif ($data === 'adm:devch_remove' && $this->auth->isSuperAdmin($userId)) {
            $cfg = $this->botSettings->devChannel();
            $cfg['enabled'] = false;
            $cfg['url'] = '';
            $this->botSettings->set('dev_channel_json', $cfg, 'json', $userId);
            $this->answerOnce($cbId, $this->translator->get('common.deleted', [], $lang));
            $s = $this->adminPanel->devChannelScreen($lang);
            $this->api->smartEdit($userId, $msgId, $s['text'], $s['markup']);
        } elseif ($data === 'adm:admins') {
            $this->answerOnce($cbId);
            $s = $this->adminPanel->adminsScreen($lang);
            $this->api->smartEdit($userId, $msgId, $s['text'], $s['markup']);
        } elseif ($data === 'adm:admin_add' && $this->auth->isSuperAdmin($userId)) {
            $this->states->set($userId, $userId, 'admin_add_bot_admin');
            $this->answerOnce($cbId);
            $this->api->smartEdit($userId, $msgId, $this->translator->get('admin.send_user_id', [], $lang), InlineKeyboard::make()->backRow($this->translator->get('common.cancel', [], $lang), 'adm:admins')->toArray());
        } elseif (str_starts_with($data, 'adm:admin_del:') && $this->auth->isSuperAdmin($userId)) {
            $this->db->execute("DELETE FROM `bot_admins` WHERE `user_id` = ? AND `role` = 'delegated_admin'", [(int) substr($data, 14)]);
            $this->answerOnce($cbId, $this->translator->get('common.deleted', [], $lang));
            $s = $this->adminPanel->adminsScreen($lang);
            $this->api->smartEdit($userId, $msgId, $s['text'], $s['markup']);
        } elseif ($data === 'adm:autoreply') {
            $this->answerOnce($cbId);
            $s = $this->adminPanel->autoRepliesScreen($lang);
            $this->api->smartEdit($userId, $msgId, $s['text'], $s['markup']);
        } elseif ($data === 'adm:ar_add') {
            $this->states->set($userId, $userId, 'admin_ar_add');
            $this->answerOnce($cbId);
            $this->api->smartEdit($userId, $msgId, $this->translator->get('ar.format_hint', [], $lang), InlineKeyboard::make()->backRow($this->translator->get('common.cancel', [], $lang), 'adm:autoreply')->toArray());
        } elseif (str_starts_with($data, 'adm:ar_del:')) {
            $this->autoReplies->deleteRule((int) substr($data, 11), null);
            $this->answerOnce($cbId, $this->translator->get('common.deleted', [], $lang));
            $s = $this->adminPanel->autoRepliesScreen($lang);
            $this->api->smartEdit($userId, $msgId, $s['text'], $s['markup']);
        } elseif ($data === 'adm:settings') {
            $this->answerOnce($cbId);
            $s = $this->adminPanel->globalSettingsScreen($lang);
            $this->api->smartEdit($userId, $msgId, $s['text'], $s['markup']);
        } elseif ($data === 'adm:logs') {
            $this->answerOnce($cbId);
            $s = $this->adminPanel->logsScreen($lang);
            $this->api->smartEdit($userId, $msgId, $s['text'], $s['markup']);
        } elseif ($data === 'adm:errors') {
            $this->answerOnce($cbId);
            $s = $this->adminPanel->errorsScreen($lang);
            $this->api->smartEdit($userId, $msgId, $s['text'], $s['markup']);
        } elseif ($data === 'adm:toggle:maint' && $this->auth->isSuperAdmin($userId)) {
            $next = !$this->botSettings->isMaintenance();
            $this->botSettings->set('maintenance_mode', $next, 'bool', $userId);
            $this->answerOnce($cbId, $this->toggleFeedback($this->translator->get('admin.btn_maint', [], $lang), $next, $lang));
            $s = $this->adminPanel->mainMenu($lang);
            $this->api->smartEdit($userId, $msgId, $s['text'], $s['markup']);
        } elseif ($data === 'adm:toggle:msub') {
            $next = !(bool) $this->botSettings->get('mandatory_sub_enabled', false);
            $this->botSettings->set('mandatory_sub_enabled', $next, 'bool', $userId);
            $this->answerOnce($cbId, $this->toggleFeedback($this->translator->get('admin.btn_msub_gate', [], $lang), $next, $lang));
            $s = $this->adminPanel->mandatorySubScreen($lang);
            $this->api->smartEdit($userId, $msgId, $s['text'], $s['markup']);
        } else {
            // Super-admin-only action attempted by delegated admin
            $this->answerOnce($cbId, $this->translator->get('common.unauthorized', [], $lang), true);
        }
    }

    private function handleGroupCallback(string $cbId, int $userId, int $msgId, string $data, string $lang): void
    {
        $parts = explode(':', $data);
        $prefix = $parts[0];
        $chatId = isset($parts[1]) ? (int) $parts[1] : 0;

        if ($chatId >= 0 || !$this->auth->canEditGroupSettings($chatId, $userId)) {
            $this->answerOnce($cbId, $this->translator->get('common.unauthorized', [], $lang), true);
            return;
        }

        if ($prefix === 'grp') {
            $this->answerOnce($cbId);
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
                default => $this->groupPanel->groupOverview($chatId, $lang),
            };
            $this->api->smartEdit($userId, $msgId, $screen['text'], $screen['markup']);
            return;
        }

        if ($prefix === 'ptog' && count($parts) >= 5) {
            $tableMap = ['p' => 'protection', 'm' => 'media', 'l' => 'links', 'c' => 'captcha'];
            $table = $tableMap[$parts[2]] ?? 'protection';
            $col = $parts[3];
            $screenKey = $parts[4];
            $newState = $this->protSettings->toggle($chatId, $table, $col);
            $label = $this->resolveToggleLabel($table, $col, $screenKey, $lang);
            $feedback = $this->toggleFeedback($label, $newState, $lang);
            $this->answerOnce($cbId, $feedback);

            $screen = match ($screenKey) {
                'media' => $this->groupPanel->mediaMenu($chatId, $lang),
                'links' => $this->groupPanel->linksMenu($chatId, $lang),
                'captcha' => $this->groupPanel->captchaMenu($chatId, $lang),
                default => $this->groupPanel->simpleModuleMenu($chatId, $screenKey, $lang),
            };
            $this->api->smartEdit($userId, $msgId, $feedback . "\n\n" . $screen['text'], $screen['markup']);
            return;
        }

        if ($prefix === 'capmode' && isset($parts[2])) {
            $this->protSettings->updateCaptchaField($chatId, 'mode', $parts[2]);
            $this->answerOnce($cbId, $this->translator->get('common.saved', [], $lang));
            $screen = $this->groupPanel->captchaMenu($chatId, $lang);
            $this->api->smartEdit($userId, $msgId, $screen['text'], $screen['markup']);
            return;
        }

        if ($prefix === 'aitog' && isset($parts[2])) {
            $field = $parts[2];
            $newState = false;
            $label = $field;
            if ($field === 'social') {
                $this->db->execute("INSERT IGNORE INTO `ai_interaction_settings` (`chat_id`) VALUES (?)", [$chatId]);
                $this->db->execute("UPDATE `ai_interaction_settings` SET `enabled` = IF(`enabled` = 1, 0, 1) WHERE `chat_id` = ?", [$chatId]);
                $newState = !empty($this->db->scalar("SELECT `enabled` FROM `ai_interaction_settings` WHERE `chat_id` = ?", [$chatId]));
                $label = $this->translator->get('ai.btn_social', [], $lang);
            } elseif (in_array($field, ['enabled', 'delete_target_message', 'delete_mod_command'], true)) {
                $this->db->execute("INSERT IGNORE INTO `ai_settings` (`chat_id`) VALUES (?)", [$chatId]);
                $this->db->execute("UPDATE `ai_settings` SET `{$field}` = IF(`{$field}` = 1, 0, 1) WHERE `chat_id` = ?", [$chatId]);
                $newState = !empty($this->db->scalar("SELECT `{$field}` FROM `ai_settings` WHERE `chat_id` = ?", [$chatId]));
                $labelKey = match ($field) {
                    'enabled' => 'ai.btn_toggle',
                    'delete_target_message' => 'ai.btn_del_target',
                    default => 'ai.btn_del_cmd',
                };
                $label = $this->translator->get($labelKey, [], $lang);
            }
            $feedback = $this->toggleFeedback($label, $newState, $lang);
            $this->answerOnce($cbId, $feedback);
            $screen = $this->groupPanel->aiMenu($chatId, $userId, $lang);
            $this->api->smartEdit($userId, $msgId, $feedback . "\n\n" . $screen['text'], $screen['markup']);
            return;
        }

        if ($prefix === 'aimode' && isset($parts[2]) && in_array($parts[2], ['autonomous', 'admin_only', 'selected_mods', 'hybrid'], true)) {
            $this->db->execute("UPDATE `ai_settings` SET `mode` = ? WHERE `chat_id` = ?", [$parts[2], $chatId]);
            $this->answerOnce($cbId, $this->translator->get('common.saved', [], $lang));
            $screen = $this->groupPanel->aiMenu($chatId, $userId, $lang);
            $this->api->smartEdit($userId, $msgId, $screen['text'], $screen['markup']);
            return;
        }

        if ($prefix === 'aiprov' && isset($parts[2]) && in_array($parts[2], ['gemini', 'groq', 'openrouter'], true)) {
            $this->db->execute("UPDATE `ai_settings` SET `provider_code` = ? WHERE `chat_id` = ?", [$parts[2], $chatId]);
            $this->answerOnce($cbId, $this->translator->get('common.saved', [], $lang));
            $screen = $this->groupPanel->aiMenu($chatId, $userId, $lang);
            $this->api->smartEdit($userId, $msgId, $screen['text'], $screen['markup']);
            return;
        }

        if ($prefix === 'aiassign') {
            $this->db->execute("UPDATE `ai_settings` SET `key_owner_user_id` = ? WHERE `chat_id` = ?", [$userId, $chatId]);
            $this->answerOnce($cbId, $this->translator->get('common.saved', [], $lang));
            $screen = $this->groupPanel->aiMenu($chatId, $userId, $lang);
            $this->api->smartEdit($userId, $msgId, $screen['text'], $screen['markup']);
            return;
        }

        if ($prefix === 'grplang' && isset($parts[2])) {
            $this->langResolver->setGroupLanguage($chatId, $parts[2]);
            $this->answerOnce($cbId, $this->translator->get('common.saved', [], $lang));
            $screen = $this->groupPanel->groupLangMenu($chatId, $lang);
            $this->api->smartEdit($userId, $msgId, $screen['text'], $screen['markup']);
            return;
        }

        if ($prefix === 'grptog' && isset($parts[2])) {
            $newState = false;
            $label = $parts[2];
            if ($parts[2] === 'welcome') {
                $this->db->execute("UPDATE `welcome_settings` SET `enabled` = IF(`enabled` = 1, 0, 1) WHERE `chat_id` = ?", [$chatId]);
                $newState = !empty($this->db->scalar("SELECT `enabled` FROM `welcome_settings` WHERE `chat_id` = ?", [$chatId]));
                $label = $this->translator->get('welcome.btn_toggle_w', [], $lang);
            } elseif ($parts[2] === 'goodbye') {
                $this->db->execute("UPDATE `goodbye_settings` SET `enabled` = IF(`enabled` = 1, 0, 1) WHERE `chat_id` = ?", [$chatId]);
                $newState = !empty($this->db->scalar("SELECT `enabled` FROM `goodbye_settings` WHERE `chat_id` = ?", [$chatId]));
                $label = $this->translator->get('welcome.btn_toggle_g', [], $lang);
            } elseif ($parts[2] === 'autoreply') {
                $this->db->execute("UPDATE `group_settings` SET `auto_replies_enabled` = IF(`auto_replies_enabled` = 1, 0, 1) WHERE `chat_id` = ?", [$chatId]);
                $newState = !empty($this->db->scalar("SELECT `auto_replies_enabled` FROM `group_settings` WHERE `chat_id` = ?", [$chatId]));
                $label = $this->translator->get('ar.title', [], $lang);
            }
            $feedback = $this->toggleFeedback($label, $newState, $lang);
            $this->answerOnce($cbId, $feedback);
            $screen = $parts[2] === 'autoreply'
                ? $this->groupPanel->autoReplyMenu($chatId, $lang)
                : $this->groupPanel->welcomeMenu($chatId, $lang);
            $this->api->smartEdit($userId, $msgId, $feedback . "\n\n" . $screen['text'], $screen['markup']);
            return;
        }

        if ($prefix === 'grpar_del' && isset($parts[2])) {
            $this->autoReplies->deleteRule((int) $parts[2], $chatId);
            $this->answerOnce($cbId, $this->translator->get('common.deleted', [], $lang));
            $screen = $this->groupPanel->autoReplyMenu($chatId, $lang);
            $this->api->smartEdit($userId, $msgId, $screen['text'], $screen['markup']);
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
                $this->answerOnce($cbId);
                $this->api->smartEdit($userId, $msgId, $this->translator->get($promptKey, [], $lang), InlineKeyboard::make()->backRow($this->translator->get('common.cancel', [], $lang), $back)->toArray());
                return;
            }
        }

        $this->answerOnce($cbId);
    }

    private function toggleFeedback(string $label, bool $enabled, string $lang): string
    {
        // Strip leading decorative emoji if duplicated by button text
        $clean = trim((string) preg_replace('/^[\p{So}\p{Sk}\x{FE0F}\s]+/u', '', $label));
        if ($clean === '') {
            $clean = trim($label);
        }
        $key = $enabled ? 'toggle.enabled_msg' : 'toggle.disabled_msg';
        return $this->translator->get($key, ['name' => $clean], $lang);
    }

    private function resolveToggleLabel(string $table, string $col, string $screenKey, string $lang): string
    {
        if ($table === 'media') {
            $key = 'media.' . substr($col, 6);
            return $this->translator->get($key, [], $lang);
        }
        if ($table === 'links') {
            $map = [
                'block_external_urls' => 'links.external',
                'block_tg_invites' => 'links.tg_invite',
                'block_tg_channels' => 'links.tg_channel',
                'block_tg_groups' => 'links.tg_group',
                'block_shorteners' => 'links.shortener',
                'block_suspicious_redirects' => 'links.redirect',
            ];
            return $this->translator->get($map[$col] ?? 'prot.links', [], $lang);
        }
        if ($table === 'captcha') {
            $map = [
                'enabled' => 'prot.captcha',
                'restrict_until_verified' => 'captcha.restrict_opt',
                'exempt_trusted' => 'captcha.exempt_opt',
            ];
            return $this->translator->get($map[$col] ?? 'prot.captcha', [], $lang);
        }
        if (str_ends_with($col, '_enabled') && $col === $screenKey . '_enabled') {
            return $this->translator->get("prot.{$screenKey}", [], $lang);
        }
        return $this->translator->get("pf.{$col}", [], $lang);
    }

    private function answerOnce(string $cbId, string $text = '', bool $showAlert = false): void
    {
        if ($this->cbAnswered) {
            return;
        }
        $this->cbAnswered = true;
        $this->api->answerCallbackQuery($cbId, $text, $showAlert);
    }
}
