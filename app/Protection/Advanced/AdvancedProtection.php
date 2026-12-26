<?php

declare(strict_types=1);

namespace App\Protection\Advanced;

use App\Database\Database;
use App\Telegram\EntityParser;
use App\Telegram\UpdateContext;

/**
 * Modular Account, Permissions, Forward, Mention-Spam, Poll, and Custom Rule protections.
 * Every sub-check enforces its own DB enabled flag independently.
 */
final class AdvancedProtection
{
    private Database $db;

    public function __construct(Database $db)
    {
        $this->db = $db;
    }

    /**
     * @param array<string, mixed> $settings
     * @return array{triggered: bool, rule: string, action: string, mute_seconds: int, reason: string, reply_text?: string}|null
     */
    public function evaluate(UpdateContext $ctx, array $settings): ?array
    {
        $chatId = $ctx->getChatId();
        if ($chatId === null || $ctx->message === null) {
            return null;
        }

        // 1. Account Protection (independent toggle)
        if (!empty($settings['account_enabled'])) {
            $from = $ctx->from();
            $acctAction = (string) ($settings['account_action'] ?? 'delete');
            if ($from !== null && !empty($settings['account_block_no_username']) && empty($from['username'])) {
                return ['triggered' => true, 'rule' => 'account_no_username', 'action' => $acctAction, 'mute_seconds' => 0, 'reason' => 'no_username'];
            }
            if ($from !== null && !empty($settings['account_block_bots']) && (!empty($from['is_bot']) || !empty($ctx->message['via_bot']))) {
                return ['triggered' => true, 'rule' => 'account_bot', 'action' => $acctAction, 'mute_seconds' => 0, 'reason' => 'bot_blocked'];
            }
            if ($from !== null && !empty($settings['account_block_suspicious_name'])) {
                $name = trim((string) ($from['first_name'] ?? '') . ' ' . (string) ($from['last_name'] ?? ''));
                if (preg_match('/(?:t\.me\/|http:\/\/|https:\/\/|@admin|support\s*bot)/i', $name) === 1) {
                    return ['triggered' => true, 'rule' => 'account_suspicious_name', 'action' => $acctAction, 'mute_seconds' => 0, 'reason' => 'suspicious_name'];
                }
            }
        }

        // 1b. New Member Permissions Window (independent toggle)
        if (!empty($settings['permissions_enabled'])) {
            $userId = $ctx->getUserId();
            $windowSec = max(60, (int) ($settings['new_member_restrict_seconds'] ?? 3600));
            if ($userId !== null && $this->isNewMember($chatId, $userId, $windowSec)) {
                if (!empty($settings['new_member_block_forwards']) && $ctx->isForward()) {
                    return ['triggered' => true, 'rule' => 'new_member_forward', 'action' => 'delete', 'mute_seconds' => 0, 'reason' => 'new_member_forward'];
                }
                if (!empty($settings['new_member_block_media']) && $ctx->getMediaType() !== null) {
                    return ['triggered' => true, 'rule' => 'new_member_media', 'action' => 'delete', 'mute_seconds' => 0, 'reason' => 'new_member_media'];
                }
                if (!empty($settings['new_member_block_links'])) {
                    $entities = EntityParser::extract($ctx->message);
                    if ($entities['urls'] !== []) {
                        return ['triggered' => true, 'rule' => 'new_member_link', 'action' => 'delete', 'mute_seconds' => 0, 'reason' => 'new_member_link'];
                    }
                }
            }
        }

        // 2. Advanced Protection (independent master switch)
        if (!empty($settings['advanced_enabled'])) {
            if (!empty($settings['block_forwards']) && $ctx->isForward()) {
                return ['triggered' => true, 'rule' => 'adv_forward', 'action' => 'delete', 'mute_seconds' => 0, 'reason' => 'forward_blocked'];
            }
            if (!empty($settings['block_channel_forwards']) && isset($ctx->message['forward_origin']['type']) && $ctx->message['forward_origin']['type'] === 'channel') {
                return ['triggered' => true, 'rule' => 'adv_channel_forward', 'action' => 'delete', 'mute_seconds' => 0, 'reason' => 'channel_forward_blocked'];
            }
            if (!empty($settings['block_polls']) && isset($ctx->message['poll'])) {
                return ['triggered' => true, 'rule' => 'adv_poll', 'action' => 'delete', 'mute_seconds' => 0, 'reason' => 'poll_blocked'];
            }
            if (!empty($settings['block_mentions_enabled'])) {
                $entities = EntityParser::extract($ctx->message);
                $mentionTotal = count($entities['mentions']) + count($entities['text_mentions']);
                $maxMentions = max(2, (int) ($settings['max_mentions'] ?? 5));
                if ($mentionTotal > $maxMentions) {
                    return ['triggered' => true, 'rule' => 'adv_mention_spam', 'action' => 'warn', 'mute_seconds' => 1800, 'reason' => 'mention_spam'];
                }
            }

            // Custom automated moderation rules
            if (!empty($settings['custom_keywords_enabled'])) {
                $text = $ctx->getText();
                if ($text !== '') {
                    $rules = $this->db->fetchAll(
                        "SELECT * FROM `custom_rules` WHERE `chat_id` = ? AND `is_enabled` = 1",
                        [$chatId]
                    );
                    foreach ($rules as $rule) {
                        $pattern = (string) $rule['pattern'];
                        $matched = match ((string) $rule['match_type']) {
                            'exact' => mb_strtolower($text) === mb_strtolower($pattern),
                            'starts_with' => str_starts_with(mb_strtolower($text), mb_strtolower($pattern)),
                            'regex' => @preg_match('~' . str_replace('~', '\~', $pattern) . '~iu', $text) === 1,
                            default => str_contains(mb_strtolower($text), mb_strtolower($pattern)),
                        };
                        if ($matched) {
                            return [
                                'triggered' => true,
                                'rule' => 'custom_rule:' . $rule['rule_name'],
                                'action' => (string) $rule['action'],
                                'mute_seconds' => 1800,
                                'reason' => 'custom_rule',
                                'reply_text' => isset($rule['action_value']) ? (string) $rule['action_value'] : '',
                            ];
                        }
                    }
                }
            }
        }

        return null;
    }

    private function isNewMember(int $chatId, int $userId, int $windowSeconds): bool
    {
        $joinedAt = $this->db->scalar("
            SELECT MAX(`created_at`) FROM `welcome_events_dedup`
            WHERE `chat_id` = ? AND `user_id` = ? AND `event_type` = 'join'
              AND `created_at` >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL ? SECOND)
        ", [$chatId, $userId, $windowSeconds]);
        if ($joinedAt !== false && $joinedAt !== null) {
            return true;
        }
        $capAt = $this->db->scalar("
            SELECT MAX(`created_at`) FROM `captcha_challenges`
            WHERE `chat_id` = ? AND `user_id` = ?
              AND `created_at` >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL ? SECOND)
        ", [$chatId, $userId, $windowSeconds]);
        return $capAt !== false && $capAt !== null;
    }
}
