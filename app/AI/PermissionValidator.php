<?php

declare(strict_types=1);

namespace App\AI;

use App\Database\Database;
use App\Security\Authorization;

/**
 * Deterministic authorization layer for EVERY AI-initiated moderation action.
 * AI can interpret intent, but PHP verifies identity, real Telegram admin status,
 * bot permissions, group boundary, target safety, and enabled policies.
 */
final class PermissionValidator
{
    private Database $db;
    private Authorization $auth;

    public function __construct(Database $db, Authorization $auth)
    {
        $this->db = $db;
        $this->auth = $auth;
    }

    /**
     * @return array{allowed: bool, reason: string}
     */
    public function validateModeratorAction(
        int $chatId,
        int $actorUserId,
        int $targetUserId,
        string $action,
        int $botId
    ): array {
        // 1. Validate action exists in strict allowlist
        if (!in_array($action, ActionParser::ALLOWED_MOD_ACTIONS, true) || $action === 'none') {
            return ['allowed' => false, 'reason' => 'invalid_action'];
        }
        // 2. Reject group-boundary or invalid IDs
        if ($chatId >= 0 || $targetUserId <= 0 || $actorUserId <= 0) {
            return ['allowed' => false, 'reason' => 'invalid_boundary'];
        }
        // 3. Never allow targeting the bot itself or self-targeting ban/mute
        if ($targetUserId === $botId) {
            return ['allowed' => false, 'reason' => 'cannot_target_bot'];
        }
        if ($targetUserId === $actorUserId && in_array($action, ['ban', 'kick', 'mute'], true)) {
            return ['allowed' => false, 'reason' => 'cannot_target_self'];
        }

        // 4. Load group AI mode & confirm AI is enabled for this group
        $aiSettings = $this->db->fetchOne("SELECT * FROM `ai_settings` WHERE `chat_id` = ?", [$chatId]);
        if ($aiSettings === null || empty($aiSettings['enabled'])) {
            return ['allowed' => false, 'reason' => 'ai_disabled'];
        }
        $aiMode = (string) ($aiSettings['mode'] ?? 'hybrid');
        if ($aiMode === 'autonomous') {
            // Autonomous mode does not accept reply commands unless actor is super admin
            if (!$this->auth->isSuperAdmin($actorUserId)) {
                return ['allowed' => false, 'reason' => 'mode_disallows_commands'];
            }
        }

        // 5. Verify requesting actor's real Telegram admin status / explicit AI permission
        if (!$this->auth->canUseAiModerator($chatId, $actorUserId, $aiMode)) {
            return ['allowed' => false, 'reason' => 'actor_not_authorized'];
        }

        // 6. Prevent moderating group creator or super admins
        if ($this->auth->isSuperAdmin($targetUserId)) {
            return ['allowed' => false, 'reason' => 'target_protected'];
        }
        $targetAdmin = $this->auth->verifyTelegramGroupAdmin($chatId, $targetUserId, true);
        if ($targetAdmin['is_creator']) {
            return ['allowed' => false, 'reason' => 'target_is_creator'];
        }
        if ($targetAdmin['is_admin'] && in_array($action, ['ban', 'kick', 'mute', 'restrict_links', 'restrict_media'], true)) {
            return ['allowed' => false, 'reason' => 'target_is_admin'];
        }

        // 7. Verify bot itself holds administrator status in the current group
        $botAdmin = $this->auth->verifyTelegramGroupAdmin($chatId, $botId, true);
        if (!$botAdmin['is_admin']) {
            return ['allowed' => false, 'reason' => 'bot_not_admin'];
        }
        if (in_array($action, ['ban', 'kick', 'mute', 'unmute', 'unban', 'restrict_links', 'restrict_media'], true)
            && isset($botAdmin['permissions']['can_restrict_members'])
            && empty($botAdmin['permissions']['can_restrict_members'])) {
            return ['allowed' => false, 'reason' => 'bot_missing_restrict_permission'];
        }
        if ($action === 'delete'
            && isset($botAdmin['permissions']['can_delete_messages'])
            && empty($botAdmin['permissions']['can_delete_messages'])) {
            return ['allowed' => false, 'reason' => 'bot_missing_delete_permission'];
        }

        return ['allowed' => true, 'reason' => 'ok'];
    }
}
