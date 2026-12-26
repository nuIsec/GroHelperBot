<?php

declare(strict_types=1);

namespace App\Handlers;

use App\Database\Database;
use App\Languages\LanguageResolver;
use App\Languages\Translator;
use App\Protection\AntiRaid\AntiRaidProtection;
use App\Protection\Captcha\CaptchaService;
use App\Protection\ProtectionSettingsService;
use App\Telegram\BotApi;
use App\Telegram\InlineKeyboard;
use App\Telegram\UpdateContext;
use App\Welcome\WelcomeService;

/**
 * Handles chat_member, my_chat_member, chat_join_request, and join/leave service messages.
 * Deduplicates joins/leaves so CAPTCHA and Welcome/Goodbye NEVER fire twice!
 */
final class MembershipHandler
{
    private Database $db;
    private BotApi $api;
    private ProtectionSettingsService $settingsService;
    private AntiRaidProtection $antiRaid;
    private CaptchaService $captcha;
    private WelcomeService $welcome;
    private LanguageResolver $langResolver;
    private Translator $translator;

    public function __construct(
        Database $db,
        BotApi $api,
        ProtectionSettingsService $settingsService,
        AntiRaidProtection $antiRaid,
        CaptchaService $captcha,
        WelcomeService $welcome,
        LanguageResolver $langResolver,
        Translator $translator
    ) {
        $this->db = $db;
        $this->api = $api;
        $this->settingsService = $settingsService;
        $this->antiRaid = $antiRaid;
        $this->captcha = $captcha;
        $this->welcome = $welcome;
        $this->langResolver = $langResolver;
        $this->translator = $translator;
    }

    public function handleChatMember(UpdateContext $ctx): void
    {
        $update = $ctx->chatMember;
        if ($update === null) {
            return;
        }
        $chat = $update['chat'] ?? [];
        $chatId = (int) ($chat['id'] ?? 0);
        $title = (string) ($chat['title'] ?? '');
        $oldStatus = (string) ($update['old_chat_member']['status'] ?? '');
        $newStatus = (string) ($update['new_chat_member']['status'] ?? '');
        $member = $update['new_chat_member']['user'] ?? [];
        $userId = (int) ($member['id'] ?? 0);
        if ($chatId === 0 || $userId === 0 || !empty($member['is_bot'])) {
            return;
        }

        $joined = in_array($oldStatus, ['left', 'kicked'], true) && in_array($newStatus, ['member', 'restricted'], true);
        $left = in_array($oldStatus, ['member', 'restricted'], true) && in_array($newStatus, ['left', 'kicked'], true);

        if ($joined) {
            $inviteLink = isset($update['invite_link']['invite_link']) ? (string) $update['invite_link']['invite_link'] : null;
            $this->onMemberJoined($chatId, $title, $member, $inviteLink);
        } elseif ($left) {
            $this->welcome->sendGoodbye($chatId, $userId, (string) ($member['first_name'] ?? ''), $title);
        }
    }

    public function handleServiceJoinLeave(UpdateContext $ctx): void
    {
        if ($ctx->message === null) {
            return;
        }
        $chat = $ctx->chat() ?? [];
        $chatId = (int) ($chat['id'] ?? 0);
        $title = (string) ($chat['title'] ?? '');

        if (!empty($ctx->message['new_chat_members']) && is_array($ctx->message['new_chat_members'])) {
            foreach ($ctx->message['new_chat_members'] as $member) {
                if (!is_array($member) || !empty($member['is_bot'])) {
                    continue;
                }
                $this->onMemberJoined($chatId, $title, $member, null);
            }
        }
        if (!empty($ctx->message['left_chat_member']) && is_array($ctx->message['left_chat_member'])) {
            $member = $ctx->message['left_chat_member'];
            if (empty($member['is_bot'])) {
                $this->welcome->sendGoodbye($chatId, (int) ($member['id'] ?? 0), (string) ($member['first_name'] ?? ''), $title);
            }
        }
    }

    public function handleMyChatMember(UpdateContext $ctx): void
    {
        $update = $ctx->myChatMember;
        if ($update === null) {
            return;
        }
        $chat = $update['chat'] ?? [];
        $chatId = (int) ($chat['id'] ?? 0);
        if ($chatId === 0) {
            return;
        }
        $newStatus = (string) ($update['new_chat_member']['status'] ?? '');
        $isAdmin = in_array($newStatus, ['administrator', 'creator'], true) ? 1 : 0;
        $isActive = !in_array($newStatus, ['left', 'kicked'], true) ? 1 : 0;
        $chatType = (string) ($chat['type'] ?? 'supergroup');
        $title = mb_substr((string) ($chat['title'] ?? ''), 0, 255);
        $actor = is_array($update['from'] ?? null) ? $update['from'] : [];
        $actorId = (!empty($actor['id']) && empty($actor['is_bot'])) ? (int) $actor['id'] : 0;
        $perms = $update['new_chat_member'];
        unset($perms['user']);

        $this->db->execute("
            INSERT INTO `groups` (`chat_id`, `title`, `username`, `chat_type`, `owner_telegram_id`, `bot_is_admin`, `bot_permissions_json`, `is_active`)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE
                `title` = VALUES(`title`),
                `username` = VALUES(`username`),
                `chat_type` = VALUES(`chat_type`),
                `owner_telegram_id` = COALESCE(`owner_telegram_id`, VALUES(`owner_telegram_id`)),
                `bot_is_admin` = VALUES(`bot_is_admin`),
                `bot_permissions_json` = VALUES(`bot_permissions_json`),
                `is_active` = VALUES(`is_active`)
        ", [
            $chatId,
            $title,
            !empty($chat['username']) ? (string) $chat['username'] : null,
            $chatType,
            $actorId > 0 ? $actorId : null,
            $isAdmin,
            json_encode($perms, JSON_UNESCAPED_UNICODE),
            $isActive,
        ]);

        if ($isActive === 1) {
            $this->settingsService->ensureGroupRows($chatId);
            $countRes = $this->api->getChatMemberCount($chatId);
            if ($countRes['ok'] && is_numeric($countRes['result'])) {
                $this->db->execute("UPDATE `groups` SET `member_count` = ? WHERE `chat_id` = ?", [(int) $countRes['result'], $chatId]);
            }

            // Immediately register the user who added/promoted the bot so the group/channel appears in "My Groups" right away
            if ($actorId > 0) {
                $actorStatus = 'administrator';
                $actorMember = $this->api->getChatMember($chatId, $actorId);
                $actorPerms = [];
                if ($actorMember['ok'] && is_array($actorMember['result'])) {
                    $st = (string) ($actorMember['result']['status'] ?? 'administrator');
                    $actorStatus = $st === 'creator' ? 'creator' : 'administrator';
                    $actorPerms = $actorMember['result'];
                    unset($actorPerms['user']);
                }
                $this->db->execute("
                    INSERT INTO `group_admins` (`chat_id`, `user_id`, `status`, `permissions_json`, `synced_at`)
                    VALUES (?, ?, ?, ?, UTC_TIMESTAMP())
                    ON DUPLICATE KEY UPDATE
                        `status` = VALUES(`status`),
                        `permissions_json` = VALUES(`permissions_json`),
                        `synced_at` = UTC_TIMESTAMP()
                ", [$chatId, $actorId, $actorStatus, json_encode($actorPerms, JSON_UNESCAPED_UNICODE)]);

                // Notify promoter immediately in private chat with a direct manage button
                $oldStatus = (string) ($update['old_chat_member']['status'] ?? '');
                $justAddedOrPromoted = in_array($oldStatus, ['left', 'kicked', 'member', 'restricted', ''], true);
                if ($justAddedOrPromoted) {
                    $uLang = $this->langResolver->forUser($actorId);
                    $typeLabel = $chatType === 'channel'
                        ? $this->translator->get('groups.type_channel', [], $uLang)
                        : $this->translator->get('groups.type_group', [], $uLang);
                    $msgKey = $isAdmin === 1 ? 'groups.linked_ok' : 'groups.linked_need_admin';
                    $msgText = $this->translator->get($msgKey, [
                        'type' => $typeLabel,
                        'title' => Translator::esc($title !== '' ? $title : (string) $chatId),
                    ], $uLang);
                    $kb = InlineKeyboard::make()
                        ->row(InlineKeyboard::callback($this->translator->get('groups.btn_open_settings', [], $uLang), "grp:{$chatId}:open"))
                        ->row(InlineKeyboard::callback($this->translator->get('menu.groups', [], $uLang), 'nav:groups'));
                    $this->api->sendMessage($actorId, $msgText, $kb->toArray());
                }
            }
        }
    }

    public function handleJoinRequest(UpdateContext $ctx): void
    {
        $req = $ctx->chatJoinRequest;
        if ($req === null) {
            return;
        }
        $chatId = (int) ($req['chat']['id'] ?? 0);
        $userId = (int) ($req['from']['id'] ?? 0);
        if ($chatId === 0 || $userId === 0) {
            return;
        }
        // Hold join requests automatically during active anti-raid lockdown
        if ($this->antiRaid->isInLockdown($chatId)) {
            return;
        }
        $this->api->approveChatJoinRequest($chatId, $userId);
    }

    /** @param array<string, mixed> $member */
    private function onMemberJoined(int $chatId, string $title, array $member, ?string $inviteLink): void
    {
        $userId = (int) ($member['id'] ?? 0);
        $firstName = (string) ($member['first_name'] ?? '');
        $this->settingsService->ensureGroupRows($chatId);

        $lang = $this->langResolver->forGroup($chatId);
        $raidActive = $this->antiRaid->recordAndCheckJoin($chatId, $userId, $inviteLink);

        // Atomic single-challenge CAPTCHA (duplicate join updates return false cleanly)
        $this->captcha->issueChallenge($chatId, $userId, $firstName, $lang);

        // Deduplicated welcome message
        if (!$raidActive) {
            $this->welcome->sendWelcome($chatId, $userId, $firstName, $title);
        }
    }
}
