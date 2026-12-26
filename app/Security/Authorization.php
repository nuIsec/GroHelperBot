<?php

declare(strict_types=1);

namespace App\Security;

use App\Database\Database;
use App\Telegram\BotApi;

/**
 * Deterministic server-side authorization layer.
 * Never trusts callback button visibility, usernames, or AI-generated JSON.
 */
final class Authorization
{
    private Database $db;
    private BotApi $api;
    /** @var int[] */
    private array $superAdminIds;

    /** @param int[] $superAdminIds */
    public function __construct(Database $db, BotApi $api, array $superAdminIds)
    {
        $this->db = $db;
        $this->api = $api;
        $this->superAdminIds = $superAdminIds;
    }

    public function isSuperAdmin(int $userId): bool
    {
        if (in_array($userId, $this->superAdminIds, true)) {
            return true;
        }
        $row = $this->db->fetchOne(
            "SELECT `role` FROM `bot_admins` WHERE `user_id` = ? AND `role` IN ('owner','super_admin')",
            [$userId]
        );
        return $row !== null;
    }

    public function isBotAdmin(int $userId): bool
    {
        if ($this->isSuperAdmin($userId)) {
            return true;
        }
        $row = $this->db->fetchOne("SELECT `id` FROM `bot_admins` WHERE `user_id` = ?", [$userId]);
        return $row !== null;
    }

    public function hasBotPermission(int $userId, string $permission): bool
    {
        if ($this->isSuperAdmin($userId)) {
            return true;
        }
        $row = $this->db->fetchOne("SELECT `permissions_json` FROM `bot_admins` WHERE `user_id` = ?", [$userId]);
        if ($row === null || empty($row['permissions_json'])) {
            return false;
        }
        $perms = json_decode((string) $row['permissions_json'], true);
        return is_array($perms) && !empty($perms[$permission]);
    }

    public function isBannedFromBot(int $userId): bool
    {
        if ($this->isSuperAdmin($userId)) {
            return false;
        }
        return (bool) $this->db->scalar("SELECT `is_banned` FROM `users` WHERE `telegram_id` = ?", [$userId]);
    }

    /**
     * Live Telegram administrator check (with DB sync).
     * @return array{is_admin: bool, is_creator: bool, permissions: array<string, mixed>}
     */
    public function verifyTelegramGroupAdmin(int $chatId, int $userId, bool $forceLive = true): array
    {
        if ($forceLive) {
            $res = $this->api->getChatMember($chatId, $userId);
            if ($res['ok'] && is_array($res['result'])) {
                $status = (string) ($res['result']['status'] ?? '');
                $isAdmin = in_array($status, ['creator', 'administrator'], true);
                $isCreator = $status === 'creator';
                if ($isAdmin) {
                    $perms = $res['result'];
                    unset($perms['user']);
                    $this->db->execute("
                        INSERT INTO `group_admins` (`chat_id`, `user_id`, `status`, `permissions_json`, `custom_title`, `synced_at`)
                        VALUES (?, ?, ?, ?, ?, UTC_TIMESTAMP())
                        ON DUPLICATE KEY UPDATE
                            `status` = VALUES(`status`),
                            `permissions_json` = VALUES(`permissions_json`),
                            `custom_title` = VALUES(`custom_title`),
                            `synced_at` = UTC_TIMESTAMP()
                    ", [
                        $chatId,
                        $userId,
                        $isCreator ? 'creator' : 'administrator',
                        json_encode($perms, JSON_UNESCAPED_UNICODE),
                        $res['result']['custom_title'] ?? null,
                    ]);
                    return ['is_admin' => true, 'is_creator' => $isCreator, 'permissions' => $perms];
                }
                // Remove stale cached admin record if demoted on Telegram
                $this->db->execute("DELETE FROM `group_admins` WHERE `chat_id` = ? AND `user_id` = ?", [$chatId, $userId]);
                return ['is_admin' => false, 'is_creator' => false, 'permissions' => []];
            }
        }

        $row = $this->db->fetchOne(
            "SELECT `status`, `permissions_json` FROM `group_admins` WHERE `chat_id` = ? AND `user_id` = ?",
            [$chatId, $userId]
        );
        if ($row === null) {
            return ['is_admin' => false, 'is_creator' => false, 'permissions' => []];
        }
        $perms = json_decode((string) ($row['permissions_json'] ?? '{}'), true);
        return [
            'is_admin' => true,
            'is_creator' => $row['status'] === 'creator',
            'permissions' => is_array($perms) ? $perms : [],
        ];
    }

    public function canEditGroupSettings(int $chatId, int $userId): bool
    {
        if ($this->isSuperAdmin($userId)) {
            return true;
        }
        $tg = $this->verifyTelegramGroupAdmin($chatId, $userId, true);
        if ($tg['is_creator'] || ($tg['is_admin'] && (!isset($tg['permissions']['can_restrict_members']) || !empty($tg['permissions']['can_restrict_members'])))) {
            return true;
        }
        $mod = $this->db->fetchOne(
            "SELECT `can_edit_settings` FROM `group_moderators` WHERE `chat_id` = ? AND `user_id` = ?",
            [$chatId, $userId]
        );
        return $mod !== null && !empty($mod['can_edit_settings']);
    }

    public function canUseAiModerator(int $chatId, int $userId, string $aiMode): bool
    {
        if ($this->isSuperAdmin($userId)) {
            return true;
        }
        $tg = $this->verifyTelegramGroupAdmin($chatId, $userId, true);
        if ($tg['is_creator']) {
            return true;
        }

        if ($aiMode === 'selected_mods') {
            $explicit = $this->db->fetchOne(
                "SELECT `id` FROM `ai_permissions` WHERE `chat_id` = ? AND `user_id` = ?",
                [$chatId, $userId]
            );
            if ($explicit !== null) {
                return true;
            }
            $mod = $this->db->fetchOne(
                "SELECT `can_use_ai` FROM `group_moderators` WHERE `chat_id` = ? AND `user_id` = ?",
                [$chatId, $userId]
            );
            return $mod !== null && !empty($mod['can_use_ai']);
        }

        if ($tg['is_admin']) {
            return true;
        }

        $explicit = $this->db->fetchOne(
            "SELECT `id` FROM `ai_permissions` WHERE `chat_id` = ? AND `user_id` = ?",
            [$chatId, $userId]
        );
        if ($explicit !== null) {
            return true;
        }
        $mod = $this->db->fetchOne(
            "SELECT `can_use_ai` FROM `group_moderators` WHERE `chat_id` = ? AND `user_id` = ?",
            [$chatId, $userId]
        );
        return $mod !== null && !empty($mod['can_use_ai']);
    }

    public function isExemptUser(int $chatId, int $userId, string $scope = 'all'): bool
    {
        if ($this->isSuperAdmin($userId)) {
            return true;
        }
        $trusted = $this->db->fetchOne(
            "SELECT `id` FROM `trusted_users` WHERE `chat_id` = ? AND `user_id` = ?",
            [$chatId, $userId]
        );
        if ($trusted !== null) {
            return true;
        }
        $exempt = $this->db->fetchOne(
            "SELECT `id` FROM `exempted_users` WHERE `chat_id` = ? AND `user_id` = ? AND (`scope` = 'all' OR `scope` = ?)",
            [$chatId, $userId, $scope]
        );
        return $exempt !== null;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listManagedGroups(int $userId): array
    {
        if ($this->isSuperAdmin($userId)) {
            return $this->db->fetchAll(
                "SELECT `chat_id`, `title`, `username`, `chat_type`, `language`, `bot_is_admin`, `member_count` FROM `groups` WHERE `is_active` = 1 ORDER BY `title` ASC"
            );
        }
        return $this->db->fetchAll("
            SELECT DISTINCT g.`chat_id`, g.`title`, g.`username`, g.`chat_type`, g.`language`, g.`bot_is_admin`, g.`member_count`
            FROM `groups` g
            LEFT JOIN `group_admins` ga ON ga.`chat_id` = g.`chat_id` AND ga.`user_id` = ?
            LEFT JOIN `group_moderators` gm ON gm.`chat_id` = g.`chat_id` AND gm.`user_id` = ? AND gm.`can_edit_settings` = 1
            WHERE g.`is_active` = 1
              AND (g.`owner_telegram_id` = ? OR ga.`user_id` IS NOT NULL OR gm.`user_id` IS NOT NULL)
            ORDER BY g.`title` ASC
        ", [$userId, $userId, $userId]);
    }
}
