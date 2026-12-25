<?php

declare(strict_types=1);

namespace App\Protection;

use App\Database\Database;
use App\Languages\LanguageResolver;
use App\Languages\Translator;
use App\Moderation\ModerationService;
use App\Protection\Advanced\AdvancedProtection;
use App\Protection\AntiFlood\AntiFloodProtection;
use App\Protection\AntiSpam\AntiSpamProtection;
use App\Protection\LinkProtection\LinkProtection;
use App\Protection\MediaProtection\MediaProtection;
use App\Protection\Profanity\ProfanityProtection;
use App\Telegram\BotApi;
use App\Telegram\UpdateContext;

/**
 * Orchestrates all independent protection modules in order.
 * ALWAYS reads protection_settings fresh from MySQL before running any check.
 * A disabled module NEVER triggers deletion, warning, mute, kick, or ban.
 */
final class ProtectionPipeline
{
    private Database $db;
    private ProtectionSettingsService $settingsService;
    private AntiFloodProtection $antiFlood;
    private AntiSpamProtection $antiSpam;
    private LinkProtection $links;
    private MediaProtection $media;
    private ProfanityProtection $profanity;
    private AdvancedProtection $advanced;
    private ModerationService $moderation;
    private BotApi $api;
    private Translator $translator;
    private LanguageResolver $langResolver;

    public function __construct(
        Database $db,
        ProtectionSettingsService $settingsService,
        AntiFloodProtection $antiFlood,
        AntiSpamProtection $antiSpam,
        LinkProtection $links,
        MediaProtection $media,
        ProfanityProtection $profanity,
        AdvancedProtection $advanced,
        ModerationService $moderation,
        BotApi $api,
        Translator $translator,
        LanguageResolver $langResolver
    ) {
        $this->db = $db;
        $this->settingsService = $settingsService;
        $this->antiFlood = $antiFlood;
        $this->antiSpam = $antiSpam;
        $this->links = $links;
        $this->media = $media;
        $this->profanity = $profanity;
        $this->advanced = $advanced;
        $this->moderation = $moderation;
        $this->api = $api;
        $this->translator = $translator;
        $this->langResolver = $langResolver;
    }

    /**
     * Evaluate incoming group message against all ENABLED protection modules.
     * Returns true if a violation was handled and further processing should stop.
     */
    public function run(UpdateContext $ctx): bool
    {
        $chatId = $ctx->getChatId();
        $userId = $ctx->getUserId();
        $msgId = $ctx->getMessageId();
        if ($chatId === null || $userId === null || $msgId === null) {
            return false;
        }

        // Always load fresh settings row directly from DB — never stale cached flags
        $settings = $this->settingsService->getProtection($chatId);

        // Record event for rolling flood/duplicate tracking only if either module is enabled
        if (!empty($settings['antiflood_enabled']) || !empty($settings['antispam_enabled'])) {
            $this->antiFlood->recordEvent($ctx);
        }

        $hit = $this->antiFlood->evaluate($ctx, $settings)
            ?? $this->media->evaluate($ctx, $settings)
            ?? $this->links->evaluate($ctx, $settings)
            ?? $this->antiSpam->evaluate($ctx, $settings)
            ?? $this->profanity->evaluate($ctx, $settings)
            ?? $this->advanced->evaluate($ctx, $settings);

        if ($hit === null || empty($hit['triggered'])) {
            return false;
        }

        $action = (string) ($hit['action'] ?? 'delete');
        $rule = (string) ($hit['rule'] ?? 'protection');
        $reason = (string) ($hit['reason'] ?? 'policy_violation');
        $muteSecs = (int) ($hit['mute_seconds'] ?? 1800);
        $lang = $this->langResolver->forGroup($chatId);

        // Log message event
        $this->db->execute("
            INSERT INTO `message_logs` (`chat_id`, `user_id`, `message_id`, `message_type`, `action_taken`, `rule_triggered`)
            VALUES (?, ?, ?, ?, ?, ?)
        ", [$chatId, $userId, $msgId, $ctx->getMediaType() ?? 'text', $action, $rule]);

        if ($action === 'log_only') {
            return false;
        }

        if ($action === 'reply' && !empty($hit['reply_text'])) {
            $this->api->sendMessage($chatId, Translator::esc((string) $hit['reply_text']), null, 'HTML', $msgId);
            return true;
        }

        // Delete offending message for all active enforcement actions
        $this->api->deleteMessage($chatId, $msgId);

        if ($action === 'warn') {
            $res = $this->moderation->execute($chatId, $userId, 'warn', null, 'protection', $rule, $reason, null, $ctx->getMessageTimestamp(), $msgId, null);
            $count = (int) ($res['warnings_count'] ?? 1);
            $maxWarns = max(1, (int) ($settings['max_warnings_global'] ?? 3));
            $escalation = (string) ($settings['warning_escalation_action'] ?? 'mute');
            $escMute = (int) ($settings['warning_mute_seconds'] ?? 3600);

            if ($count >= $maxWarns) {
                $this->moderation->execute($chatId, $userId, $escalation, null, 'protection', $rule . '_escalation', 'max_warnings', $escalation === 'mute' ? $escMute : null, $ctx->getMessageTimestamp(), $msgId, null);
                $this->api->sendMessage($chatId, $this->translator->get('mod.escalated', ['count' => $count, 'max' => $maxWarns], $lang));
            } else {
                $this->api->sendMessage($chatId, $this->translator->get('mod.warned_auto', ['count' => $count, 'max' => $maxWarns], $lang));
            }
            return true;
        }

        if (in_array($action, ['mute', 'ban', 'kick'], true)) {
            $this->moderation->execute(
                $chatId,
                $userId,
                $action,
                null,
                'protection',
                $rule,
                $reason,
                $action === 'mute' ? $muteSecs : null,
                $ctx->getMessageTimestamp(),
                $msgId,
                null
            );
            return true;
        }

        // delete-only already executed above
        $this->moderation->execute($chatId, $userId, 'delete', null, 'protection', $rule, $reason, null, $ctx->getMessageTimestamp(), $msgId, null);
        return true;
    }
}
