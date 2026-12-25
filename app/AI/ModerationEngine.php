<?php

declare(strict_types=1);

namespace App\AI;

use App\Languages\LanguageResolver;
use App\Languages\Translator;
use App\Moderation\ModerationService;
use App\Security\Authorization;
use App\Security\PromptInjectionGuard;
use App\Telegram\BotApi;
use App\Telegram\UpdateContext;

/**
 * Autonomous AI message analyzer (Mode A / Mode D Hybrid).
 * Evaluates every eligible group message conservatively using confidence thresholds
 * and per-group rules. Treats AI failure safely (never claims moderation succeeded).
 */
final class ModerationEngine
{
    private AIManager $ai;
    private ContextManager $context;
    private Authorization $auth;
    private ModerationService $moderation;
    private BotApi $api;
    private Translator $translator;
    private LanguageResolver $langResolver;

    public function __construct(
        AIManager $ai,
        ContextManager $context,
        Authorization $auth,
        ModerationService $moderation,
        BotApi $api,
        Translator $translator,
        LanguageResolver $langResolver
    ) {
        $this->ai = $ai;
        $this->context = $context;
        $this->auth = $auth;
        $this->moderation = $moderation;
        $this->api = $api;
        $this->translator = $translator;
        $this->langResolver = $langResolver;
    }

    public function analyzeMessage(UpdateContext $ctx): bool
    {
        $chatId = $ctx->getChatId();
        $userId = $ctx->getUserId();
        $msgId = $ctx->getMessageId();
        $text = $ctx->getText();
        if ($chatId === null || $userId === null || $msgId === null || $text === '' || mb_strlen($text) < 3) {
            return false;
        }

        $settings = $this->context->getGroupAiSettings($chatId);
        if (empty($settings['enabled'])) {
            return false;
        }
        $mode = (string) ($settings['mode'] ?? 'hybrid');
        if (!in_array($mode, ['autonomous', 'hybrid'], true)) {
            return false;
        }
        $keyOwner = isset($settings['key_owner_user_id']) ? (int) $settings['key_owner_user_id'] : 0;
        if ($keyOwner <= 0) {
            return false;
        }
        if (!empty($settings['exempt_admins']) && $this->auth->verifyTelegramGroupAdmin($chatId, $userId, false)['is_admin']) {
            return false;
        }
        if ($this->auth->isExemptUser($chatId, $userId, 'ai')) {
            return false;
        }

        $lang = $this->langResolver->forGroupAi($chatId);
        $systemPrompt = $this->context->buildPolicyPrompt($settings, $lang)
            . "\nDetect genuine insults, harassment, threats, obfuscated profanity (Arabic/English/Spanish/Chinese/Russian), or spam. "
            . "Do NOT flag harmless educational discussion, neutral quotes, or friendly banter. "
            . "Return JSON ONLY: {\"violation\":boolean,\"category\":\"insult|profanity|threat|harassment|spam|none\",\"confidence\":0.0-1.0,\"reason\":\"short\"}";

        $userPrompt = PromptInjectionGuard::wrapUntrusted($text);
        $res = $this->ai->completeForOwner(
            $keyOwner,
            (string) ($settings['provider_code'] ?? 'gemini'),
            isset($settings['model']) ? (string) $settings['model'] : null,
            $systemPrompt,
            $userPrompt,
            true
        );

        if (!$res['ok']) {
            $this->ai->logDecision($chatId, $userId, $msgId, 'auto_moderation', [
                'provider' => $res['provider'],
                'model' => $res['model'],
                'decision' => 'provider_error',
                'latency_ms' => $res['latency_ms'],
                'error' => $res['error'],
            ]);
            return false;
        }

        $verdict = ActionParser::parseModerationVerdict($res['text']);
        $threshold = max(0.5, min(0.99, (float) ($settings['confidence_threshold'] ?? 0.78)));

        if (!$verdict['violation'] || $verdict['confidence'] < $threshold) {
            $this->ai->logDecision($chatId, $userId, $msgId, 'auto_moderation', [
                'provider' => $res['provider'],
                'model' => $res['model'],
                'category' => $verdict['category'],
                'confidence' => $verdict['confidence'],
                'decision' => $verdict['violation'] ? 'below_threshold' : 'allow',
                'latency_ms' => $res['latency_ms'],
            ]);
            return false;
        }

        $actionTaken = 'flagged';
        if (!empty($settings['auto_delete'])) {
            $this->api->deleteMessage($chatId, $msgId);
            $actionTaken = 'deleted';
        }
        if (!empty($settings['auto_warn'])) {
            $warnRes = $this->moderation->execute($chatId, $userId, 'warn', null, 'ai_auto', 'ai_' . $verdict['category'], $verdict['reason'], null, $ctx->getMessageTimestamp(), $msgId, null);
            $count = (int) ($warnRes['warnings_count'] ?? 1);
            $maxWarns = max(1, (int) ($settings['max_warnings'] ?? 3));
            $banThreshold = max($maxWarns + 1, (int) ($settings['ban_threshold'] ?? 6));
            $muteSecs = max(60, (int) ($settings['mute_duration_seconds'] ?? 3600));

            if ($count >= $banThreshold) {
                $this->moderation->execute($chatId, $userId, 'ban', null, 'ai_auto', 'ai_ban_threshold', $verdict['reason'], null, $ctx->getMessageTimestamp(), $msgId, null);
                $actionTaken = 'banned';
            } elseif ($count >= $maxWarns) {
                $this->moderation->execute($chatId, $userId, 'mute', null, 'ai_auto', 'ai_mute_threshold', $verdict['reason'], $muteSecs, $ctx->getMessageTimestamp(), $msgId, null);
                $actionTaken = 'muted';
            } else {
                $actionTaken = 'warned';
                $this->api->sendMessage($chatId, $this->translator->get('ai.auto_warning', ['count' => $count, 'max' => $maxWarns], $this->langResolver->forGroup($chatId)));
            }
        }

        $this->ai->logDecision($chatId, $userId, $msgId, 'auto_moderation', [
            'provider' => $res['provider'],
            'model' => $res['model'],
            'category' => $verdict['category'],
            'confidence' => $verdict['confidence'],
            'decision' => 'enforced',
            'action_taken' => $actionTaken,
            'latency_ms' => $res['latency_ms'],
        ]);
        return true;
    }
}
