<?php

declare(strict_types=1);

namespace App\Telegram;

final class UpdateContext
{
    /** @var array<string, mixed> */
    public readonly array $raw;
    public readonly int $updateId;
    public readonly string $type;
    /** @var array<string, mixed>|null */
    public readonly ?array $message;
    /** @var array<string, mixed>|null */
    public readonly ?array $callbackQuery;
    /** @var array<string, mixed>|null */
    public readonly ?array $chatMember;
    /** @var array<string, mixed>|null */
    public readonly ?array $myChatMember;
    /** @var array<string, mixed>|null */
    public readonly ?array $chatJoinRequest;

    /** @param array<string, mixed> $raw */
    public function __construct(array $raw)
    {
        $this->raw = $raw;
        $this->updateId = (int) ($raw['update_id'] ?? 0);

        if (isset($raw['callback_query']) && is_array($raw['callback_query'])) {
            $this->type = 'callback_query';
            $this->callbackQuery = $raw['callback_query'];
            $this->message = isset($raw['callback_query']['message']) && is_array($raw['callback_query']['message'])
                ? $raw['callback_query']['message']
                : null;
            $this->chatMember = null;
            $this->myChatMember = null;
            $this->chatJoinRequest = null;
        } elseif (isset($raw['edited_message']) && is_array($raw['edited_message'])) {
            $this->type = 'edited_message';
            $this->message = $raw['edited_message'];
            $this->callbackQuery = null;
            $this->chatMember = null;
            $this->myChatMember = null;
            $this->chatJoinRequest = null;
        } elseif (isset($raw['message']) && is_array($raw['message'])) {
            $this->type = 'message';
            $this->message = $raw['message'];
            $this->callbackQuery = null;
            $this->chatMember = null;
            $this->myChatMember = null;
            $this->chatJoinRequest = null;
        } elseif (isset($raw['chat_member']) && is_array($raw['chat_member'])) {
            $this->type = 'chat_member';
            $this->chatMember = $raw['chat_member'];
            $this->message = null;
            $this->callbackQuery = null;
            $this->myChatMember = null;
            $this->chatJoinRequest = null;
        } elseif (isset($raw['my_chat_member']) && is_array($raw['my_chat_member'])) {
            $this->type = 'my_chat_member';
            $this->myChatMember = $raw['my_chat_member'];
            $this->message = null;
            $this->callbackQuery = null;
            $this->chatMember = null;
            $this->chatJoinRequest = null;
        } elseif (isset($raw['chat_join_request']) && is_array($raw['chat_join_request'])) {
            $this->type = 'chat_join_request';
            $this->chatJoinRequest = $raw['chat_join_request'];
            $this->message = null;
            $this->callbackQuery = null;
            $this->chatMember = null;
            $this->myChatMember = null;
        } else {
            $this->type = 'unknown';
            $this->message = null;
            $this->callbackQuery = null;
            $this->chatMember = null;
            $this->myChatMember = null;
            $this->chatJoinRequest = null;
        }
    }

    /** @return array<string, mixed>|null */
    public function chat(): ?array
    {
        if (isset($this->message['chat']) && is_array($this->message['chat'])) {
            return $this->message['chat'];
        }
        if (isset($this->chatMember['chat']) && is_array($this->chatMember['chat'])) {
            return $this->chatMember['chat'];
        }
        if (isset($this->myChatMember['chat']) && is_array($this->myChatMember['chat'])) {
            return $this->myChatMember['chat'];
        }
        if (isset($this->chatJoinRequest['chat']) && is_array($this->chatJoinRequest['chat'])) {
            return $this->chatJoinRequest['chat'];
        }
        return null;
    }

    /** @return array<string, mixed>|null */
    public function from(): ?array
    {
        if (isset($this->callbackQuery['from']) && is_array($this->callbackQuery['from'])) {
            return $this->callbackQuery['from'];
        }
        if (isset($this->message['from']) && is_array($this->message['from'])) {
            return $this->message['from'];
        }
        if (isset($this->chatMember['from']) && is_array($this->chatMember['from'])) {
            return $this->chatMember['from'];
        }
        if (isset($this->myChatMember['from']) && is_array($this->myChatMember['from'])) {
            return $this->myChatMember['from'];
        }
        if (isset($this->chatJoinRequest['from']) && is_array($this->chatJoinRequest['from'])) {
            return $this->chatJoinRequest['from'];
        }
        return null;
    }

    public function getChatId(): ?int
    {
        $chat = $this->chat();
        return isset($chat['id']) ? (int) $chat['id'] : null;
    }

    public function getChatType(): string
    {
        $chat = $this->chat();
        return (string) ($chat['type'] ?? '');
    }

    public function getUserId(): ?int
    {
        $from = $this->from();
        return isset($from['id']) ? (int) $from['id'] : null;
    }

    public function isPrivate(): bool
    {
        return $this->getChatType() === 'private';
    }

    public function isGroup(): bool
    {
        return in_array($this->getChatType(), ['group', 'supergroup'], true);
    }

    public function getText(): string
    {
        if ($this->message === null) {
            return '';
        }
        return trim((string) ($this->message['text'] ?? $this->message['caption'] ?? ''));
    }

    public function getMessageId(): ?int
    {
        return isset($this->message['message_id']) ? (int) $this->message['message_id'] : null;
    }

    public function getCallbackData(): string
    {
        return (string) ($this->callbackQuery['data'] ?? '');
    }

    public function getCallbackId(): string
    {
        return (string) ($this->callbackQuery['id'] ?? '');
    }

    /** @return array<string, mixed>|null */
    public function getReplyToMessage(): ?array
    {
        return isset($this->message['reply_to_message']) && is_array($this->message['reply_to_message'])
            ? $this->message['reply_to_message']
            : null;
    }

    public function isCommand(): bool
    {
        $text = $this->getText();
        return $text !== '' && str_starts_with($text, '/');
    }

    public function getCommandName(): ?string
    {
        $text = $this->getText();
        if (!str_starts_with($text, '/')) {
            return null;
        }
        $first = strtok($text, " \n\t");
        if ($first === false) {
            return null;
        }
        // Strip /cmd@botusername suffix
        $cmd = explode('@', $first, 2)[0];
        return strtolower($cmd);
    }

    public function isForward(): bool
    {
        if ($this->message === null) {
            return false;
        }
        return isset($this->message['forward_origin'])
            || isset($this->message['forward_from'])
            || isset($this->message['forward_from_chat']);
    }

    public function getMediaType(): ?string
    {
        if ($this->message === null) {
            return null;
        }
        foreach (['photo', 'video', 'animation', 'sticker', 'document', 'audio', 'voice', 'video_note', 'contact', 'location', 'poll'] as $key) {
            if (isset($this->message[$key])) {
                return $key;
            }
        }
        return null;
    }

    public function isServiceMessage(): bool
    {
        if ($this->message === null) {
            return false;
        }
        foreach ([
            'new_chat_members', 'left_chat_member', 'new_chat_title', 'new_chat_photo',
            'delete_chat_photo', 'pinned_message', 'group_chat_created', 'supergroup_chat_created',
            'message_auto_delete_timer_changed', 'video_chat_started', 'video_chat_ended',
        ] as $key) {
            if (isset($this->message[$key])) {
                return true;
            }
        }
        return false;
    }

    public function isBotSender(): bool
    {
        $from = $this->from();
        return !empty($from['is_bot']);
    }

    public function getMessageTimestamp(): int
    {
        return isset($this->message['date']) ? (int) $this->message['date'] : time();
    }
}
