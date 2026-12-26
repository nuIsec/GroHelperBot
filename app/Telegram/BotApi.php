<?php

declare(strict_types=1);

namespace App\Telegram;

use App\Core\HttpClient;
use App\Core\Logger;
use App\Core\SecretMasker;

/**
 * Thin, production-ready Telegram Bot API client using official methods.
 */
final class BotApi
{
    private string $token;
    private string $apiBase;
    private HttpClient $http;
    private Logger $logger;
    private ?int $botId = null;
    private ?string $botUsername = null;

    public function __construct(string $token, HttpClient $http, Logger $logger)
    {
        $this->token = trim($token);
        SecretMasker::register($this->token);
        $this->apiBase = 'https://api.telegram.org/bot' . $this->token;
        $this->http = $http;
        $this->logger = $logger;
    }

    /**
     * @param array<string, mixed> $params
     * @return array{ok: bool, result: mixed, error_code: int|null, description: string|null, retry_after: int|null, permanent_error: bool}
     */
    public function call(string $method, array $params = [], int $timeout = 15): array
    {
        if ($this->token === '') {
            return [
                'ok' => false,
                'result' => null,
                'error_code' => 0,
                'description' => 'BOT_TOKEN is not configured.',
                'retry_after' => null,
                'permanent_error' => true,
            ];
        }

        $url = $this->apiBase . '/' . ltrim($method, '/');
        $response = $this->http->postJson($url, $params, [], $timeout, 1);
        $json = $response['json'];

        if (is_array($json) && ($json['ok'] ?? false) === true) {
            return [
                'ok' => true,
                'result' => $json['result'] ?? null,
                'error_code' => null,
                'description' => null,
                'retry_after' => null,
                'permanent_error' => false,
            ];
        }

        $errorCode = is_array($json) && isset($json['error_code']) ? (int) $json['error_code'] : $response['status'];
        $description = is_array($json) && isset($json['description'])
            ? SecretMasker::mask((string) $json['description'])
            : ($response['error'] ?? 'Unknown Telegram API error');
        $retryAfter = is_array($json) && isset($json['parameters']['retry_after'])
            ? (int) $json['parameters']['retry_after']
            : $response['retry_after'];

        $permanent = in_array($errorCode, [400, 401, 403, 404], true) && !str_contains(strtolower($description), 'message is not modified');

        if ($errorCode !== 400 || !str_contains(strtolower($description), 'message is not modified')) {
            $this->logger->warning('Telegram API call failed', [
                'method' => $method,
                'error_code' => $errorCode,
                'description' => $description,
            ]);
        }

        return [
            'ok' => false,
            'result' => null,
            'error_code' => $errorCode,
            'description' => $description,
            'retry_after' => $retryAfter,
            'permanent_error' => $permanent,
        ];
    }

    /** @return array<string, mixed> */
    public function getMe(): array
    {
        return $this->call('getMe');
    }

    public function getBotId(): ?int
    {
        if ($this->botId !== null) {
            return $this->botId;
        }
        // Fast extraction from BOT_TOKEN prefix ("123456789:ABC...")
        $parts = explode(':', $this->token, 2);
        if (isset($parts[0]) && ctype_digit($parts[0])) {
            $this->botId = (int) $parts[0];
            return $this->botId;
        }
        $me = $this->getMe();
        if ($me['ok'] && is_array($me['result']) && isset($me['result']['id'])) {
            $this->botId = (int) $me['result']['id'];
            $this->botUsername = (string) ($me['result']['username'] ?? '');
        }
        return $this->botId;
    }

    public function getBotUsername(): ?string
    {
        if ($this->botUsername !== null) {
            return $this->botUsername;
        }
        $me = $this->getMe();
        if ($me['ok'] && is_array($me['result']) && isset($me['result']['username'])) {
            $this->botUsername = (string) $me['result']['username'];
        }
        return $this->botUsername;
    }

    /**
     * @param string[] $allowedUpdates
     * @return array<string, mixed>
     */
    public function setWebhook(string $url, string $secretToken, array $allowedUpdates, int $maxConnections = 40, bool $dropPending = false): array
    {
        return $this->call('setWebhook', [
            'url' => $url,
            'secret_token' => $secretToken,
            'allowed_updates' => $allowedUpdates,
            'max_connections' => $maxConnections,
            'drop_pending_updates' => $dropPending,
        ]);
    }

    /** @return array<string, mixed> */
    public function getWebhookInfo(): array
    {
        return $this->call('getWebhookInfo');
    }

    /** @return array<string, mixed> */
    public function deleteWebhook(bool $dropPending = false): array
    {
        return $this->call('deleteWebhook', ['drop_pending_updates' => $dropPending]);
    }

    /**
     * @param array<int, array{command: string, description: string}> $commands
     * @param array<string, mixed>|null $scope
     * @return array<string, mixed>
     */
    public function setMyCommands(array $commands, ?array $scope = null, ?string $languageCode = null): array
    {
        $params = ['commands' => $commands];
        if ($scope !== null) {
            $params['scope'] = $scope;
        }
        if ($languageCode !== null && $languageCode !== '') {
            $params['language_code'] = $languageCode;
        }
        return $this->call('setMyCommands', $params);
    }

    /** @param array<string, mixed>|null $scope */
    public function deleteMyCommands(?array $scope = null, ?string $languageCode = null): array
    {
        $params = [];
        if ($scope !== null) {
            $params['scope'] = $scope;
        }
        if ($languageCode !== null && $languageCode !== '') {
            $params['language_code'] = $languageCode;
        }
        return $this->call('deleteMyCommands', $params);
    }

    /** @param array<string, mixed>|null $replyMarkup */
    public function sendMessage(int|string $chatId, string $text, ?array $replyMarkup = null, ?string $parseMode = 'HTML', ?int $replyToMessageId = null, bool $disablePreview = true): array
    {
        $params = [
            'chat_id' => $chatId,
            'text' => $text,
            'link_preview_options' => ['is_disabled' => $disablePreview],
        ];
        if ($parseMode !== null) {
            $params['parse_mode'] = $parseMode;
        }
        if ($replyMarkup !== null) {
            $params['reply_markup'] = $replyMarkup;
        }
        if ($replyToMessageId !== null) {
            $params['reply_parameters'] = ['message_id' => $replyToMessageId, 'allow_sending_without_reply' => true];
        }
        return $this->call('sendMessage', $params);
    }

    /** @param array<string, mixed>|null $replyMarkup */
    public function sendPhoto(int|string $chatId, string $photo, ?string $caption = null, ?array $replyMarkup = null, ?string $parseMode = 'HTML'): array
    {
        $params = [
            'chat_id' => $chatId,
            'photo' => $photo,
        ];
        if ($caption !== null && $caption !== '') {
            $params['caption'] = $caption;
        }
        if ($parseMode !== null) {
            $params['parse_mode'] = $parseMode;
        }
        if ($replyMarkup !== null) {
            $params['reply_markup'] = $replyMarkup;
        }
        return $this->call('sendPhoto', $params);
    }

    /** @param array<string, mixed>|null $replyMarkup */
    public function sendVideo(int|string $chatId, string $video, ?string $caption = null, ?array $replyMarkup = null, ?string $parseMode = 'HTML'): array
    {
        $params = ['chat_id' => $chatId, 'video' => $video];
        if ($caption !== null && $caption !== '') {
            $params['caption'] = $caption;
        }
        if ($parseMode !== null) {
            $params['parse_mode'] = $parseMode;
        }
        if ($replyMarkup !== null) {
            $params['reply_markup'] = $replyMarkup;
        }
        return $this->call('sendVideo', $params);
    }

    /** @param array<string, mixed>|null $replyMarkup */
    public function sendDocument(int|string $chatId, string $document, ?string $caption = null, ?array $replyMarkup = null, ?string $parseMode = 'HTML'): array
    {
        $params = ['chat_id' => $chatId, 'document' => $document];
        if ($caption !== null && $caption !== '') {
            $params['caption'] = $caption;
        }
        if ($parseMode !== null) {
            $params['parse_mode'] = $parseMode;
        }
        if ($replyMarkup !== null) {
            $params['reply_markup'] = $replyMarkup;
        }
        return $this->call('sendDocument', $params);
    }

    /** @param array<string, mixed>|null $replyMarkup */
    public function sendAnimation(int|string $chatId, string $animation, ?string $caption = null, ?array $replyMarkup = null, ?string $parseMode = 'HTML'): array
    {
        $params = ['chat_id' => $chatId, 'animation' => $animation];
        if ($caption !== null && $caption !== '') {
            $params['caption'] = $caption;
        }
        if ($parseMode !== null) {
            $params['parse_mode'] = $parseMode;
        }
        if ($replyMarkup !== null) {
            $params['reply_markup'] = $replyMarkup;
        }
        return $this->call('sendAnimation', $params);
    }

    public function sendSticker(int|string $chatId, string $sticker): array
    {
        return $this->call('sendSticker', ['chat_id' => $chatId, 'sticker' => $sticker]);
    }

    public function forwardMessage(int|string $chatId, int|string $fromChatId, int $messageId): array
    {
        return $this->call('forwardMessage', [
            'chat_id' => $chatId,
            'from_chat_id' => $fromChatId,
            'message_id' => $messageId,
        ]);
    }

    /** @param array<string, mixed>|null $replyMarkup */
    public function editMessageText(int|string $chatId, int $messageId, string $text, ?array $replyMarkup = null, ?string $parseMode = 'HTML'): array
    {
        $params = [
            'chat_id' => $chatId,
            'message_id' => $messageId,
            'text' => $text,
            'link_preview_options' => ['is_disabled' => true],
        ];
        if ($parseMode !== null) {
            $params['parse_mode'] = $parseMode;
        }
        if ($replyMarkup !== null) {
            $params['reply_markup'] = $replyMarkup;
        }
        return $this->call('editMessageText', $params);
    }

    /** @param array<string, mixed>|null $replyMarkup */
    public function editMessageCaption(int|string $chatId, int $messageId, string $caption, ?array $replyMarkup = null, ?string $parseMode = 'HTML'): array
    {
        $params = [
            'chat_id' => $chatId,
            'message_id' => $messageId,
            'caption' => $caption,
        ];
        if ($parseMode !== null) {
            $params['parse_mode'] = $parseMode;
        }
        if ($replyMarkup !== null) {
            $params['reply_markup'] = $replyMarkup;
        }
        return $this->call('editMessageCaption', $params);
    }

    /**
     * Safely edits either a text message or a photo/media caption message.
     * Prevents frozen inline buttons when navigating away from /start photo screens.
     *
     * @param array<string, mixed>|null $replyMarkup
     * @return array<string, mixed>
     */
    public function smartEdit(int|string $chatId, int $messageId, string $text, ?array $replyMarkup = null, ?string $parseMode = 'HTML'): array
    {
        $res = $this->editMessageText($chatId, $messageId, $text, $replyMarkup, $parseMode);
        if ($res['ok']) {
            return $res;
        }

        $desc = strtolower((string) ($res['description'] ?? ''));

        // Content is identical — treat as success so no error or duplicate message appears
        if (str_contains($desc, 'message is not modified')) {
            return array_merge($res, ['ok' => true]);
        }

        // Message is a photo/media message (e.g., /start with welcome image)
        if (str_contains($desc, 'no text in the message to edit')) {
            if (mb_strlen(strip_tags($text)) <= 1020) {
                $capRes = $this->editMessageCaption($chatId, $messageId, $text, $replyMarkup, $parseMode);
                if ($capRes['ok']) {
                    return $capRes;
                }
                $capDesc = strtolower((string) ($capRes['description'] ?? ''));
                if (str_contains($capDesc, 'message is not modified')) {
                    return array_merge($capRes, ['ok' => true]);
                }
            }
            // Replace photo message with a clean text message if caption exceeds 1024 chars or caption edit failed
            $this->deleteMessage($chatId, $messageId);
            return $this->sendMessage($chatId, $text, $replyMarkup, $parseMode);
        }

        // Message was deleted or cannot be edited — send a fresh message so navigation continues seamlessly
        if (
            str_contains($desc, 'message to edit not found')
            || str_contains($desc, "message can't be edited")
            || str_contains($desc, 'message_id_invalid')
        ) {
            return $this->sendMessage($chatId, $text, $replyMarkup, $parseMode);
        }

        // Any other unexpected edit failure (e.g. HTML entity edge case): retry once safely as plain text or sendMessage
        return $this->sendMessage($chatId, $text, $replyMarkup, $parseMode);
    }

    public function answerCallbackQuery(string $callbackQueryId, string $text = '', bool $showAlert = false): array
    {
        $params = ['callback_query_id' => $callbackQueryId, 'show_alert' => $showAlert];
        if ($text !== '') {
            $params['text'] = mb_substr($text, 0, 195);
        }
        return $this->call('answerCallbackQuery', $params, 8);
    }

    public function deleteMessage(int|string $chatId, int $messageId): array
    {
        return $this->call('deleteMessage', ['chat_id' => $chatId, 'message_id' => $messageId], 8);
    }

    public function getChat(int|string $chatId): array
    {
        return $this->call('getChat', ['chat_id' => $chatId]);
    }

    public function getChatMember(int|string $chatId, int $userId): array
    {
        return $this->call('getChatMember', ['chat_id' => $chatId, 'user_id' => $userId]);
    }

    public function getChatAdministrators(int|string $chatId): array
    {
        return $this->call('getChatAdministrators', ['chat_id' => $chatId]);
    }

    public function getChatMemberCount(int|string $chatId): array
    {
        return $this->call('getChatMemberCount', ['chat_id' => $chatId]);
    }

    /** @param array<string, bool> $permissions */
    public function restrictChatMember(int|string $chatId, int $userId, array $permissions, int $untilDate = 0): array
    {
        $params = [
            'chat_id' => $chatId,
            'user_id' => $userId,
            'permissions' => $permissions,
            'use_independent_chat_permissions' => true,
        ];
        if ($untilDate > 0) {
            $params['until_date'] = $untilDate;
        }
        return $this->call('restrictChatMember', $params);
    }

    public function banChatMember(int|string $chatId, int $userId, int $untilDate = 0, bool $revokeMessages = false): array
    {
        $params = [
            'chat_id' => $chatId,
            'user_id' => $userId,
            'revoke_messages' => $revokeMessages,
        ];
        if ($untilDate > 0) {
            $params['until_date'] = $untilDate;
        }
        return $this->call('banChatMember', $params);
    }

    public function unbanChatMember(int|string $chatId, int $userId, bool $onlyIfBanned = true): array
    {
        return $this->call('unbanChatMember', [
            'chat_id' => $chatId,
            'user_id' => $userId,
            'only_if_banned' => $onlyIfBanned,
        ]);
    }

    public function kickChatMember(int|string $chatId, int $userId): array
    {
        $ban = $this->banChatMember($chatId, $userId, time() + 60);
        if (!$ban['ok']) {
            return $ban;
        }
        return $this->unbanChatMember($chatId, $userId, false);
    }

    /** @param array<string, bool> $rights */
    public function promoteChatMember(int|string $chatId, int $userId, array $rights): array
    {
        return $this->call('promoteChatMember', array_merge([
            'chat_id' => $chatId,
            'user_id' => $userId,
        ], $rights));
    }

    public function approveChatJoinRequest(int|string $chatId, int $userId): array
    {
        return $this->call('approveChatJoinRequest', ['chat_id' => $chatId, 'user_id' => $userId]);
    }

    public function declineChatJoinRequest(int|string $chatId, int $userId): array
    {
        return $this->call('declineChatJoinRequest', ['chat_id' => $chatId, 'user_id' => $userId]);
    }

    /** @return array<string, bool> */
    public static function mutedPermissions(): array
    {
        return [
            'can_send_messages' => false,
            'can_send_audios' => false,
            'can_send_documents' => false,
            'can_send_photos' => false,
            'can_send_videos' => false,
            'can_send_video_notes' => false,
            'can_send_voice_notes' => false,
            'can_send_polls' => false,
            'can_send_other_messages' => false,
            'can_add_web_page_previews' => false,
            'can_change_info' => false,
            'can_invite_users' => false,
            'can_pin_messages' => false,
            'can_manage_topics' => false,
        ];
    }

    /** @return array<string, bool> */
    public static function defaultMemberPermissions(): array
    {
        return [
            'can_send_messages' => true,
            'can_send_audios' => true,
            'can_send_documents' => true,
            'can_send_photos' => true,
            'can_send_videos' => true,
            'can_send_video_notes' => true,
            'can_send_voice_notes' => true,
            'can_send_polls' => true,
            'can_send_other_messages' => true,
            'can_add_web_page_previews' => true,
            'can_change_info' => false,
            'can_invite_users' => true,
            'can_pin_messages' => false,
            'can_manage_topics' => false,
        ];
    }
}
