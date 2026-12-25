<?php

declare(strict_types=1);

namespace App\Telegram;

/**
 * Resolves Telegram channel/group identifiers submitted by admins for Mandatory Subscription:
 * - @username
 * - https://t.me/username
 * - https://t.me/+INVITE_HASH or https://t.me/joinchat/HASH
 * - Numeric chat IDs (-100xxxxxxxxxx)
 * - Forwarded messages from channels/groups (forward_origin / forward_from_chat)
 * - Messages sent inside a target group
 */
final class ChatResolver
{
    /**
     * @param array<string, mixed> $message
     * @return array{kind: string, identifier: string|int|null, invite_url: string|null, suggested_type: string|null, needs_forward: bool}
     */
    public static function parseInput(array $message): array
    {
        // 1. Forwarded message (Bot API 7.x forward_origin + legacy forward_from_chat)
        $origin = $message['forward_origin'] ?? null;
        if (is_array($origin)) {
            $originType = (string) ($origin['type'] ?? '');
            if ($originType === 'channel' && isset($origin['chat']['id'])) {
                $chat = $origin['chat'];
                $username = !empty($chat['username']) ? '@' . $chat['username'] : null;
                return [
                    'kind' => 'chat_id',
                    'identifier' => (int) $chat['id'],
                    'invite_url' => $username ? 'https://t.me/' . $chat['username'] : null,
                    'suggested_type' => 'channel',
                    'needs_forward' => false,
                ];
            }
            if ($originType === 'chat' && isset($origin['sender_chat']['id'])) {
                $chat = $origin['sender_chat'];
                $username = !empty($chat['username']) ? '@' . $chat['username'] : null;
                return [
                    'kind' => 'chat_id',
                    'identifier' => (int) $chat['id'],
                    'invite_url' => $username ? 'https://t.me/' . $chat['username'] : null,
                    'suggested_type' => 'group',
                    'needs_forward' => false,
                ];
            }
        }
        if (isset($message['forward_from_chat']['id'])) {
            $chat = $message['forward_from_chat'];
            $type = (($chat['type'] ?? '') === 'channel') ? 'channel' : 'group';
            $username = !empty($chat['username']) ? $chat['username'] : null;
            return [
                'kind' => 'chat_id',
                'identifier' => (int) $chat['id'],
                'invite_url' => $username ? 'https://t.me/' . $username : null,
                'suggested_type' => $type,
                'needs_forward' => false,
            ];
        }

        $text = trim((string) ($message['text'] ?? $message['caption'] ?? ''));
        if ($text === '') {
            return ['kind' => 'invalid', 'identifier' => null, 'invite_url' => null, 'suggested_type' => null, 'needs_forward' => false];
        }

        // 2. Numeric Telegram chat ID (e.g. -1001234567890)
        if (preg_match('/^-?\d{5,20}$/', $text)) {
            return [
                'kind' => 'chat_id',
                'identifier' => (int) $text,
                'invite_url' => null,
                'suggested_type' => null,
                'needs_forward' => false,
            ];
        }

        // 3. Private Telegram invite link (cannot be resolved directly to chat_id without forward/message)
        if (preg_match('~^(?:https?://)?(?:t\.me|telegram\.me|telegram\.dog)/(\+[A-Za-z0-9_\-]+|joinchat/[A-Za-z0-9_\-]+)~i', $text, $m)) {
            $url = 'https://t.me/' . $m[1];
            return [
                'kind' => 'private_invite',
                'identifier' => null,
                'invite_url' => $url,
                'suggested_type' => null,
                'needs_forward' => true,
            ];
        }

        // 4. Public Telegram link (https://t.me/username or https://t.me/username/123)
        if (preg_match('~^(?:https?://)?(?:t\.me|telegram\.me|telegram\.dog)/([A-Za-z][A-Za-z0-9_]{3,31})(?:/\d+)?/?(?:\?.*)?$~i', $text, $m)) {
            $username = $m[1];
            return [
                'kind' => 'username',
                'identifier' => '@' . $username,
                'invite_url' => 'https://t.me/' . $username,
                'suggested_type' => null,
                'needs_forward' => false,
            ];
        }

        // 5. Public @username
        if (preg_match('/^@([A-Za-z][A-Za-z0-9_]{3,31})$/', $text, $m)) {
            $username = $m[1];
            return [
                'kind' => 'username',
                'identifier' => '@' . $username,
                'invite_url' => 'https://t.me/' . $username,
                'suggested_type' => null,
                'needs_forward' => false,
            ];
        }

        // 6. External website URL
        if (preg_match('~^https?://[^\s]+$~i', $text)) {
            return [
                'kind' => 'website',
                'identifier' => $text,
                'invite_url' => $text,
                'suggested_type' => 'website',
                'needs_forward' => false,
            ];
        }

        return ['kind' => 'invalid', 'identifier' => null, 'invite_url' => null, 'suggested_type' => null, 'needs_forward' => false];
    }

    /**
     * Resolve and verify bot administrator status using official Telegram Bot API calls.
     *
     * @param array<string, mixed> $parsed
     * @return array{ok: bool, error_code: string|null, chat_id: int|null, title: string|null, username: string|null, chat_type: string|null, invite_url: string|null, bot_is_admin: bool, bot_can_invite: bool}
     */
    public static function verifyWithTelegram(BotApi $api, array $parsed): array
    {
        if (($parsed['needs_forward'] ?? false) === true) {
            return [
                'ok' => false,
                'error_code' => 'private_invite_needs_forward',
                'chat_id' => null,
                'title' => null,
                'username' => null,
                'chat_type' => null,
                'invite_url' => $parsed['invite_url'] ?? null,
                'bot_is_admin' => false,
                'bot_can_invite' => false,
            ];
        }

        $identifier = $parsed['identifier'] ?? null;
        if ($identifier === null || ($parsed['kind'] ?? '') === 'invalid') {
            return [
                'ok' => false,
                'error_code' => 'invalid_identifier',
                'chat_id' => null,
                'title' => null,
                'username' => null,
                'chat_type' => null,
                'invite_url' => null,
                'bot_is_admin' => false,
                'bot_can_invite' => false,
            ];
        }

        $chatRes = $api->getChat($identifier);
        if (!$chatRes['ok'] || !is_array($chatRes['result'])) {
            return [
                'ok' => false,
                'error_code' => 'chat_unreachable',
                'chat_id' => null,
                'title' => null,
                'username' => null,
                'chat_type' => null,
                'invite_url' => $parsed['invite_url'] ?? null,
                'bot_is_admin' => false,
                'bot_can_invite' => false,
            ];
        }

        $chat = $chatRes['result'];
        $chatId = (int) ($chat['id'] ?? 0);
        $rawType = (string) ($chat['type'] ?? '');
        $chatType = $rawType === 'channel' ? 'channel' : 'group';
        $title = (string) ($chat['title'] ?? $identifier);
        $username = !empty($chat['username']) ? (string) $chat['username'] : null;
        $inviteUrl = (string) ($parsed['invite_url'] ?? ($username ? 'https://t.me/' . $username : ($chat['invite_link'] ?? '')));

        $botId = $api->getBotId();
        if ($botId === null) {
            return [
                'ok' => false,
                'error_code' => 'bot_id_unavailable',
                'chat_id' => $chatId,
                'title' => $title,
                'username' => $username,
                'chat_type' => $chatType,
                'invite_url' => $inviteUrl,
                'bot_is_admin' => false,
                'bot_can_invite' => false,
            ];
        }

        $memberRes = $api->getChatMember($chatId, $botId);
        if (!$memberRes['ok'] || !is_array($memberRes['result'])) {
            return [
                'ok' => false,
                'error_code' => 'bot_not_admin',
                'chat_id' => $chatId,
                'title' => $title,
                'username' => $username,
                'chat_type' => $chatType,
                'invite_url' => $inviteUrl,
                'bot_is_admin' => false,
                'bot_can_invite' => false,
            ];
        }

        $status = (string) ($memberRes['result']['status'] ?? '');
        $isAdmin = in_array($status, ['administrator', 'creator'], true);
        $canInvite = $status === 'creator' || !empty($memberRes['result']['can_invite_users']);

        if (!$isAdmin) {
            return [
                'ok' => false,
                'error_code' => 'bot_not_admin',
                'chat_id' => $chatId,
                'title' => $title,
                'username' => $username,
                'chat_type' => $chatType,
                'invite_url' => $inviteUrl,
                'bot_is_admin' => false,
                'bot_can_invite' => false,
            ];
        }

        return [
            'ok' => true,
            'error_code' => null,
            'chat_id' => $chatId,
            'title' => $title,
            'username' => $username,
            'chat_type' => $chatType,
            'invite_url' => $inviteUrl !== '' ? $inviteUrl : null,
            'bot_is_admin' => true,
            'bot_can_invite' => $canInvite,
        ];
    }
}
