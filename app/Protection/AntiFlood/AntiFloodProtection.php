<?php

declare(strict_types=1);

namespace App\Protection\AntiFlood;

use App\Database\Database;
use App\Protection\Profanity\TextNormalizer;
use App\Telegram\UpdateContext;

/**
 * Independent Anti-Flood module.
 * Groups Telegram albums (media_group_id) as one logical message.
 * When antiflood_enabled == 0, NEVER takes any moderation action.
 */
final class AntiFloodProtection
{
    private Database $db;

    public function __construct(Database $db)
    {
        $this->db = $db;
    }

    /**
     * Record message event for flood/spam window tracking.
     */
    public function recordEvent(UpdateContext $ctx): void
    {
        $chatId = $ctx->getChatId();
        $userId = $ctx->getUserId();
        $msgId = $ctx->getMessageId();
        if ($chatId === null || $userId === null || $msgId === null) {
            return;
        }
        $mediaGroupId = isset($ctx->message['media_group_id']) ? (string) $ctx->message['media_group_id'] : null;
        if ($mediaGroupId !== null) {
            // Treat album as one logical message
            $exists = $this->db->scalar(
                "SELECT `id` FROM `flood_events` WHERE `chat_id` = ? AND `user_id` = ? AND `media_group_id` = ? LIMIT 1",
                [$chatId, $userId, $mediaGroupId]
            );
            if ($exists !== false && $exists !== null) {
                return;
            }
        }

        $text = $ctx->getText();
        $hash = $text !== '' ? hash('sha256', TextNormalizer::normalize($text)) : null;

        $this->db->execute("
            INSERT INTO `flood_events` (`chat_id`, `user_id`, `message_id`, `media_group_id`, `content_hash`, `is_forward`)
            VALUES (?, ?, ?, ?, ?, ?)
        ", [$chatId, $userId, $msgId, $mediaGroupId, $hash, $ctx->isForward() ? 1 : 0]);
    }

    /**
     * @param array<string, mixed> $settings
     * @return array{triggered: bool, rule: string, action: string, mute_seconds: int, reason: string}|null
     */
    public function evaluate(UpdateContext $ctx, array $settings): ?array
    {
        if (empty($settings['antiflood_enabled'])) {
            return null;
        }

        $chatId = $ctx->getChatId();
        $userId = $ctx->getUserId();
        if ($chatId === null || $userId === null) {
            return null;
        }

        $action = (string) ($settings['antiflood_action'] ?? 'mute');
        $muteSeconds = (int) ($settings['antiflood_mute_seconds'] ?? 600);
        $maxMsgs = max(2, (int) ($settings['antiflood_max_messages'] ?? 7));
        $window = max(2, (int) ($settings['antiflood_window_seconds'] ?? 10));

        // 1. Message burst frequency limit
        $recentCount = (int) $this->db->scalar("
            SELECT COUNT(*) FROM `flood_events`
            WHERE `chat_id` = ? AND `user_id` = ?
              AND `created_at` >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL ? SECOND)
        ", [$chatId, $userId, $window]);

        if ($recentCount > $maxMsgs) {
            return [
                'triggered' => true,
                'rule' => 'antiflood_rate',
                'action' => $action,
                'mute_seconds' => $muteSeconds,
                'reason' => 'message_flood',
            ];
        }

        $text = $ctx->getText();
        if ($text !== '') {
            // 2. Repeated character flood
            if (!empty($settings['antiflood_repeat_chars_enabled'])) {
                $maxRepeat = max(4, (int) ($settings['antiflood_max_repeat_chars'] ?? 8));
                if (preg_match('/(.)\1{' . $maxRepeat . ',}/u', $text) === 1) {
                    return [
                        'triggered' => true,
                        'rule' => 'antiflood_chars',
                        'action' => $action,
                        'mute_seconds' => $muteSeconds,
                        'reason' => 'repeated_chars',
                    ];
                }
            }

            // 3. Excessive emoji flood
            if (!empty($settings['antiflood_emoji_enabled'])) {
                $maxEmoji = max(5, (int) ($settings['antiflood_max_emojis'] ?? 15));
                $emojiCount = preg_match_all('/[\x{1F300}-\x{1FAFF}\x{2600}-\x{27BF}]/u', $text);
                if ($emojiCount !== false && $emojiCount > $maxEmoji) {
                    return [
                        'triggered' => true,
                        'rule' => 'antiflood_emoji',
                        'action' => $action,
                        'mute_seconds' => $muteSeconds,
                        'reason' => 'excessive_emoji',
                    ];
                }
            }
        }

        return null;
    }

    public function cleanupOld(): int
    {
        return $this->db->execute("DELETE FROM `flood_events` WHERE `created_at` < DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 HOUR)");
    }
}
