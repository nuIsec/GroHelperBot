<?php

declare(strict_types=1);

namespace App\Handlers;

use App\AI\ModerationEngine;
use App\AI\ModeratorReplyHandler;
use App\AI\SocialInteraction;
use App\AutoReply\AutoReplyService;
use App\Database\Database;
use App\Languages\LanguageResolver;
use App\Middleware\GroupCommandSuppressionMiddleware;
use App\Protection\Captcha\CaptchaService;
use App\Protection\ProtectionPipeline;
use App\Security\Authorization;
use App\Telegram\BotApi;
use App\Telegram\UpdateContext;

/**
 * Group message processing pipeline:
 * 1. Suppresses /start & slash commands silently inside groups
 * 2. Deletes service messages if enabled
 * 3. Checks pending typed CAPTCHA answer
 * 4. Runs authorized moderator reply-based natural-language AI commands
 * 5. Runs independent protection modules (reading fresh DB enabled flags!)
 * 6. Runs autonomous AI moderation engine when enabled
 * 7. Runs multilingual auto-replies & natural social interaction
 */
final class GroupHandler
{
    private Database $db;
    private BotApi $api;
    private GroupCommandSuppressionMiddleware $cmdSuppress;
    private CaptchaService $captcha;
    private ModeratorReplyHandler $modReplies;
    private ProtectionPipeline $protections;
    private ModerationEngine $aiMod;
    private AutoReplyService $autoReplies;
    private SocialInteraction $social;
    private Authorization $auth;
    private LanguageResolver $langResolver;

    public function __construct(
        Database $db,
        BotApi $api,
        GroupCommandSuppressionMiddleware $cmdSuppress,
        CaptchaService $captcha,
        ModeratorReplyHandler $modReplies,
        ProtectionPipeline $protections,
        ModerationEngine $aiMod,
        AutoReplyService $autoReplies,
        SocialInteraction $social,
        Authorization $auth,
        LanguageResolver $langResolver
    ) {
        $this->db = $db;
        $this->api = $api;
        $this->cmdSuppress = $cmdSuppress;
        $this->captcha = $captcha;
        $this->modReplies = $modReplies;
        $this->protections = $protections;
        $this->aiMod = $aiMod;
        $this->autoReplies = $autoReplies;
        $this->social = $social;
        $this->auth = $auth;
        $this->langResolver = $langResolver;
    }

    public function handle(UpdateContext $ctx): void
    {
        $chatId = $ctx->getChatId();
        $userId = $ctx->getUserId();
        $msgId = $ctx->getMessageId();
        if ($chatId === null || $userId === null || $msgId === null) {
            return;
        }

        // Track group metadata lightly
        $chat = $ctx->chat() ?? [];
        $this->db->execute("
            INSERT INTO `groups` (`chat_id`, `title`, `username`, `chat_type`, `is_active`)
            VALUES (?, ?, ?, ?, 1)
            ON DUPLICATE KEY UPDATE
                `title` = VALUES(`title`),
                `username` = VALUES(`username`),
                `is_active` = 1
        ", [
            $chatId,
            mb_substr((string) ($chat['title'] ?? ''), 0, 255),
            !empty($chat['username']) ? (string) $chat['username'] : null,
            (string) ($chat['type'] ?? 'supergroup'),
        ]);

        // 1. Mandatory rule: suppress /start & all slash commands in groups
        if ($this->cmdSuppress->handle($ctx)) {
            return;
        }

        // 2. Service message cleanup (excluding join/leave handled by MembershipHandler)
        if ($ctx->isServiceMessage()) {
            $cleanup = (int) ($this->db->scalar("SELECT `delete_service_messages` FROM `group_settings` WHERE `chat_id` = ?", [$chatId]) ?: 0);
            if ($cleanup === 0) {
                $pRow = $this->db->fetchOne("SELECT `advanced_enabled`, `cleanup_service_messages` FROM `protection_settings` WHERE `chat_id` = ?", [$chatId]);
                if ($pRow !== null && !empty($pRow['advanced_enabled']) && !empty($pRow['cleanup_service_messages'])) {
                    $cleanup = 1;
                }
            }
            if ($cleanup === 1) {
                $this->api->deleteMessage($chatId, $msgId);
            }
            return;
        }

        // Never react to messages from self
        if ($userId === ($this->api->getBotId() ?? -1)) {
            return;
        }

        $groupLang = $this->langResolver->forGroup($chatId);

        // 3. Pending typed CAPTCHA response
        if ($this->captcha->hasPending($chatId, $userId) && $ctx->getText() !== '') {
            if ($this->captcha->verifyTextAnswer($chatId, $userId, $msgId, $ctx->getText(), $groupLang)) {
                return;
            }
        }

        // 4. Reply-based natural-language AI moderator commands
        if ($ctx->getReplyToMessage() !== null && $this->modReplies->handle($ctx)) {
            return;
        }

        // Exempt group admins and explicitly exempted members from automated protection rules
        $isAdmin = $this->auth->verifyTelegramGroupAdmin($chatId, $userId, false)['is_admin'];
        if (!$isAdmin && !$this->auth->isExemptUser($chatId, $userId)) {
            // 5. Independent modular protection center (reads fresh DB enabled state!)
            if ($this->protections->run($ctx)) {
                return;
            }
            // 6. Autonomous contextual AI moderation engine
            if ($this->aiMod->analyzeMessage($ctx)) {
                return;
            }
        }

        // Skip edited messages for social chat & auto-replies
        if ($ctx->type === 'edited_message') {
            return;
        }

        // 7. Multilingual automatic replies
        if ($this->autoReplies->handle($ctx)) {
            return;
        }

        // 8. Natural conversational AI interaction
        $this->social->handle($ctx);
    }
}
