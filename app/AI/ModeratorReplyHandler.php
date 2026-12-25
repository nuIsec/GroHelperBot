<?php

declare(strict_types=1);

namespace App\AI;

use App\Languages\LanguageResolver;
use App\Languages\Translator;
use App\Moderation\DurationParser;
use App\Moderation\ModerationService;
use App\Security\Authorization;
use App\Security\PromptInjectionGuard;
use App\Telegram\BotApi;
use App\Telegram\UpdateContext;

/**
 * Handles natural-language reply-based moderation commands from authorized moderators.
 * Tracks original_message_id (target user) and command_message_id (moderator) INDEPENDENTLY.
 * Starts duration countdown from the moderator's original message timestamp.
 * Generates naturally varied multilingual confirmation messages.
 */
final class ModeratorReplyHandler
{
    private AIManager $ai;
    private ContextManager $context;
    private PermissionValidator $validator;
    private Authorization $auth;
    private ModerationService $moderation;
    private BotApi $api;
    private Translator $translator;
    private LanguageResolver $langResolver;

    public function __construct(
        AIManager $ai,
        ContextManager $context,
        PermissionValidator $validator,
        Authorization $auth,
        ModerationService $moderation,
        BotApi $api,
        Translator $translator,
        LanguageResolver $langResolver
    ) {
        $this->ai = $ai;
        $this->context = $context;
        $this->validator = $validator;
        $this->auth = $auth;
        $this->moderation = $moderation;
        $this->api = $api;
        $this->translator = $translator;
        $this->langResolver = $langResolver;
    }

    public function handle(UpdateContext $ctx): bool
    {
        $reply = $ctx->getReplyToMessage();
        $chatId = $ctx->getChatId();
        $actorId = $ctx->getUserId();
        $cmdMsgId = $ctx->getMessageId();
        $text = $ctx->getText();

        if ($reply === null || $chatId === null || $actorId === null || $cmdMsgId === null || $text === '') {
            return false;
        }

        $settings = $this->context->getGroupAiSettings($chatId);
        if (empty($settings['enabled'])) {
            return false;
        }
        $aiMode = (string) ($settings['mode'] ?? 'hybrid');
        if ($aiMode === 'autonomous') {
            return false;
        }

        // Fast authorization gate before spending an AI call
        if (!$this->auth->canUseAiModerator($chatId, $actorId, $aiMode)) {
            return false;
        }

        $targetUserId = isset($reply['from']['id']) ? (int) $reply['from']['id'] : 0;
        $originalMsgId = isset($reply['message_id']) ? (int) $reply['message_id'] : 0;
        if ($targetUserId <= 0 || $originalMsgId <= 0) {
            return false;
        }

        // Interpret intent via deterministic multilingual regex first, falling back to AI for nuanced phrasing
        $intent = $this->fastParse($text);
        $providerUsed = 'deterministic';
        $modelUsed = 'local';
        $latency = 0;

        if ($intent === null) {
            $keyOwner = isset($settings['key_owner_user_id']) ? (int) $settings['key_owner_user_id'] : 0;
            if ($keyOwner <= 0) {
                return false;
            }
            $systemPrompt = "You interpret a group moderator's reply message as a moderation command in any language (Arabic, English, Spanish, Chinese, Russian). "
                . "Allowed actions: none, warn, mute, unmute, ban, unban, kick, delete, restrict_links, restrict_media. "
                . "If the message is just normal conversation and NOT a moderation instruction, return action=\"none\". "
                . "Return JSON ONLY: {\"action\":\"...\",\"duration_seconds\":number_or_null,\"delete_target\":boolean,\"confidence\":0.0-1.0,\"needs_clarification\":boolean}";

            $res = $this->ai->completeForOwner(
                $keyOwner,
                (string) ($settings['provider_code'] ?? 'gemini'),
                isset($settings['model']) ? (string) $settings['model'] : null,
                $systemPrompt,
                PromptInjectionGuard::wrapUntrusted($text),
                true
            );
            if (!$res['ok']) {
                return false;
            }
            $intent = ActionParser::parseModeratorIntent($res['text']);
            $providerUsed = $res['provider'];
            $modelUsed = $res['model'];
            $latency = $res['latency_ms'];
            if ($intent['confidence'] < 0.72) {
                return false;
            }
        }

        if ($intent['action'] === 'none') {
            return false;
        }

        // Moderator's reply language preference (strictly independent of group UI if explicitly set)
        $modLang = $this->detectReplyLanguage($text, $this->langResolver->forUser($actorId));

        if ($intent['needs_clarification']) {
            $this->api->sendMessage($chatId, $this->translator->get('ai.clarify_command', [], $modLang), null, 'HTML', $cmdMsgId);
            return true;
        }

        // If moderator wrote a duration in text, parse deterministically so AI can never miscalculate
        $parsedDuration = DurationParser::parseSeconds($text);
        $durationSeconds = $parsedDuration ?? $intent['duration_seconds'];

        $botId = $this->api->getBotId() ?? 0;
        $authCheck = $this->validator->validateModeratorAction($chatId, $actorId, $targetUserId, $intent['action'], $botId);
        if (!$authCheck['allowed']) {
            $this->ai->logDecision($chatId, $actorId, $cmdMsgId, 'moderator_command', [
                'provider' => $providerUsed,
                'model' => $modelUsed,
                'decision' => 'denied:' . $authCheck['reason'],
                'latency_ms' => $latency,
            ]);
            return false;
        }

        // Execute real Telegram operation using command issued timestamp!
        $issuedAtUnix = $ctx->getMessageTimestamp();
        $modRes = $this->moderation->execute(
            $chatId,
            $targetUserId,
            $intent['action'],
            $actorId,
            'ai_command',
            'ai_reply_' . $intent['action'],
            mb_substr($text, 0, 200),
            $durationSeconds,
            $issuedAtUnix,
            $originalMsgId,
            $cmdMsgId
        );

        if (!$modRes['ok']) {
            $this->api->sendMessage($chatId, $this->translator->get('ai.action_failed', ['error' => Translator::esc((string) ($modRes['error'] ?? 'Telegram API error'))], $modLang), null, 'HTML', $cmdMsgId);
            return true;
        }

        // Delete ORIGINAL target user message when requested or configured (NEVER confuse IDs!)
        if (($intent['delete_target'] && !empty($settings['delete_target_message'])) || $intent['action'] === 'delete') {
            $this->api->deleteMessage($chatId, $originalMsgId);
        }
        // Delete moderator's command message when configured
        if (!empty($settings['delete_mod_command'])) {
            $this->api->deleteMessage($chatId, $cmdMsgId);
        }

        $confirmation = $this->buildVariedConfirmation($intent['action'], $durationSeconds, $modLang);
        $this->api->sendMessage($chatId, $confirmation);

        $this->ai->logDecision($chatId, $targetUserId, $originalMsgId, 'moderator_command', [
            'provider' => $providerUsed,
            'model' => $modelUsed,
            'decision' => 'executed',
            'action_taken' => $intent['action'],
            'latency_ms' => $latency,
        ]);
        return true;
    }

    /**
     * Fast deterministic parser for clear commands across all 5 languages.
     * @return array{action: string, duration_seconds: int|null, delete_target: bool, confidence: float, needs_clarification: bool, reply_hint: string}|null
     */
    private function fastParse(string $text): ?array
    {
        $t = mb_strtolower(trim($text));
        if (mb_strlen($t) > 120) {
            return null;
        }
        $duration = DurationParser::parseSeconds($t);

        $map = [
            'unmute' => '/^(?:unmute(?:\s+him|\s+her|\s+this\s+user)?|فك\s*الكتم|الغاء\s*الكتم|إلغاء\s*الكتم|افتح\s*الكتم|quitar\s*silencio|desilenciar|解除禁言|размутить)/iu',
            'unban' => '/^(?:unban(?:\s+him|\s+her|\s+this\s+user)?|فك\s*الحظر|الغاء\s*الحظر|إلغاء\s*الحظر|desbanear|解除封禁|разбанить)/iu',
            'mute' => '/^(?:mute\b|اكتمه?|مكتومه?\b|كتم\b|اسكته|sil[eé]nci[ao]|禁言|замуть|мут\b)/iu',
            'ban' => '/^(?:ban\b|احظره|حظر\b|باند|banea(?:lo|r)?|封禁|забань|бан\b)/iu',
            'kick' => '/^(?:kick\b|اطرده|طرد\b|طلعه|expuls[ao]|踢出|кикни|кик\b)/iu',
            'warn' => '/^(?:warn\b|حذره|انذار|إنذار|advierte|警告|варн|предупреди)/iu',
            'delete' => '/^(?:delete\s*(?:this|his|her)?\s*(?:message|msg)?|امسح\s*(?:رسالته|الرسالة)?|احذف\s*(?:رسالته|الرسالة)?|حذفه|borra|删除|удали)/iu',
        ];

        foreach ($map as $action => $regex) {
            if (preg_match($regex, $t) === 1) {
                return [
                    'action' => $action,
                    'duration_seconds' => $duration,
                    'delete_target' => in_array($action, ['mute', 'ban', 'kick', 'delete', 'warn'], true),
                    'confidence' => 0.95,
                    'needs_clarification' => false,
                    'reply_hint' => '',
                ];
            }
        }
        return null;
    }

    private function detectReplyLanguage(string $text, string $fallback): string
    {
        if (preg_match('/\p{Arabic}/u', $text) === 1) {
            return 'ar';
        }
        if (preg_match('/\p{Han}/u', $text) === 1) {
            return 'zh';
        }
        if (preg_match('/\p{Cyrillic}/u', $text) === 1) {
            return 'ru';
        }
        if (preg_match('/(?:siléncialo|silencialo|banear|expulsar|advierte|borra|hora)/iu', $text) === 1) {
            return 'es';
        }
        if (preg_match('/\b(?:mute|ban|kick|warn|unmute|unban|delete)\b/i', $text) === 1) {
            return 'en';
        }
        return $fallback;
    }

    private function buildVariedConfirmation(string $action, ?int $durationSeconds, string $lang): string
    {
        $dur = $durationSeconds !== null ? DurationParser::formatHuman($durationSeconds, $lang) : '';

        $pools = [
            'ar' => [
                'mute' => $dur !== ''
                    ? ["🔇 تم تقييد المستخدم بنجاح! ⏳ سيتم فك الكتم تلقائياً بعد {$dur}.", "✅ تم تنفيذ الكتم، وهيقدر يرجع للمشاركة بعد {$dur}.", "🤐 تم كتم العضو لمدة {$dur} وحذف المخالفة."]
                    : ['🔇 تم تقييد المستخدم بنجاح.', '✅ تمام، تم كتم العضو.', '🤐 تم تنفيذ الكتم بنجاح.'],
                'unmute' => ['🔓 تم فك الكتم، يقدر يشارك معانا من جديد.', '✅ تم رفع التقييد عن العضو بنجاح.'],
                'ban' => ['🚫 تم حظر العضو وإبعاده عن المجموعة بنجاح.', '⛔ تم تنفيذ الحظر وإزالة العضو.'],
                'unban' => ['✅ تم فك الحظر عن العضو بنجاح.', '🔓 أصبح بإمكان العضو الانضمام مجدداً.'],
                'kick' => ['👋 تم إخراج العضو من المجموعة بنجاح.', '🚫 تم طرد العضو وإزالة المخالفة.'],
                'warn' => ['⚠️ تم توجيه إنذار للعضو وتسجيل المخالفة.', '📌 تم إضافة تحذير إلى سجل العضو.'],
                'delete' => ['🗑️ تم حذف الرسالة المخالفة بنجاح.', '✅ تمت إزالة الرسالة.'],
            ],
            'en' => [
                'mute' => $dur !== ''
                    ? ["🔇 Member muted for {$dur}. Permissions will restore automatically.", "✅ Done! User has been restricted for {$dur}."]
                    : ['🔇 Member muted successfully.', '✅ User has been restricted.'],
                'unmute' => ['🔓 Member unmuted! They can participate again.', '✅ Restrictions lifted successfully.'],
                'ban' => ['🚫 Member banned from the group.', '⛔ Ban executed successfully.'],
                'unban' => ['✅ Member unbanned successfully.', '🔓 User can rejoin the group now.'],
                'kick' => ['👋 Member removed from the group.', '🚫 User has been kicked.'],
                'warn' => ['⚠️ Warning issued and recorded.', '📌 Member has been warned.'],
                'delete' => ['🗑️ Message deleted.', '✅ Offending message removed.'],
            ],
            'es' => [
                'mute' => $dur !== ''
                    ? ["🔇 Usuario silenciado durante {$dur}.", "✅ Hecho, restringido por {$dur}."]
                    : ['🔇 Usuario silenciado correctamente.'],
                'unmute' => ['🔓 Silencio retirado, ya puede participar.'],
                'ban' => ['🚫 Usuario expulsado y bloqueado del grupo.'],
                'unban' => ['✅ Bloqueo retirado correctamente.'],
                'kick' => ['👋 Usuario eliminado del grupo.'],
                'warn' => ['⚠️ Advertencia registrada para el usuario.'],
                'delete' => ['🗑️ Mensaje eliminado correctamente.'],
            ],
            'zh' => [
                'mute' => $dur !== ''
                    ? ["🔇 已禁言该成员 {$dur}，到期后将自动解除。", "✅ 操作完成，禁言时长：{$dur}。"]
                    : ['🔇 已成功禁言该成员。'],
                'unmute' => ['🔓 已解除禁言，成员可以继续发言。'],
                'ban' => ['🚫 已封禁该成员。'],
                'unban' => ['✅ 已解除封禁。'],
                'kick' => ['👋 已将该成员移出群组。'],
                'warn' => ['⚠️ 已向该成员发出警告。'],
                'delete' => ['🗑️ 已删除该消息。'],
            ],
            'ru' => [
                'mute' => $dur !== ''
                    ? ["🔇 Участник заглушён на {$dur}.", "✅ Готово! Ограничение на {$dur}."]
                    : ['🔇 Участник успешно заглушён.'],
                'unmute' => ['🔓 Ограничение снято, участник снова может писать.'],
                'ban' => ['🚫 Участник заблокирован в группе.'],
                'unban' => ['✅ Блокировка снята.'],
                'kick' => ['👋 Участник исключён из группы.'],
                'warn' => ['⚠️ Предупреждение выдано и записано.'],
                'delete' => ['🗑️ Сообщение удалено.'],
            ],
        ];

        $langPool = $pools[$lang] ?? $pools['en'];
        $options = $langPool[$action] ?? ['✅ Done.'];
        return $options[random_int(0, count($options) - 1)];
    }
}
