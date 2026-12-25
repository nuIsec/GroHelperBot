<?php

declare(strict_types=1);

namespace App\Protection\AntiSpam;

use App\Database\Database;
use App\Protection\Profanity\TextNormalizer;
use App\Telegram\UpdateContext;

/**
 * Independent Anti-Spam module.
 * Checks antispam_enabled fresh from DB; when disabled, NEVER takes any action.
 */
final class AntiSpamProtection
{
    private Database $db;

    public function __construct(Database $db)
    {
        $this->db = $db;
    }

    /**
     * @param array<string, mixed> $settings
     * @return array{triggered: bool, rule: string, action: string, mute_seconds: int, reason: string}|null
     */
    public function evaluate(UpdateContext $ctx, array $settings): ?array
    {
        if (empty($settings['antispam_enabled'])) {
            return null;
        }

        $chatId = $ctx->getChatId();
        $userId = $ctx->getUserId();
        $text = $ctx->getText();
        if ($chatId === null || $userId === null) {
            return null;
        }

        $action = (string) ($settings['antispam_action'] ?? 'warn');
        $muteSeconds = (int) ($settings['antispam_mute_seconds'] ?? 3600);
        $window = max(5, (int) ($settings['antispam_window_seconds'] ?? 30));
        $dupThreshold = max(2, (int) ($settings['antispam_duplicate_threshold'] ?? 2));

        // 1. Repeated / duplicate message detection
        if (!empty($settings['antispam_duplicates']) && $text !== '' && mb_strlen($text) >= 6) {
            $norm = TextNormalizer::normalize($text);
            $hash = hash('sha256', $norm);
            $count = (int) $this->db->scalar("
                SELECT COUNT(*) FROM `flood_events`
                WHERE `chat_id` = ? AND `user_id` = ? AND `content_hash` = ?
                  AND `created_at` >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL ? SECOND)
            ", [$chatId, $userId, $hash, $window]);

            if ($count >= $dupThreshold) {
                return [
                    'triggered' => true,
                    'rule' => 'antispam_duplicate',
                    'action' => $action,
                    'mute_seconds' => $muteSeconds,
                    'reason' => 'duplicate_spam',
                ];
            }
        }

        // 2. Repeated forwarding spam
        if (!empty($settings['antispam_forwards']) && $ctx->isForward()) {
            $fwdCount = (int) $this->db->scalar("
                SELECT COUNT(*) FROM `flood_events`
                WHERE `chat_id` = ? AND `user_id` = ? AND `is_forward` = 1
                  AND `created_at` >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL ? SECOND)
            ", [$chatId, $userId, $window]);
            if ($fwdCount >= $dupThreshold) {
                return [
                    'triggered' => true,
                    'rule' => 'antispam_forward',
                    'action' => $action,
                    'mute_seconds' => $muteSeconds,
                    'reason' => 'forward_spam',
                ];
            }
        }

        // 3. Promotional / advertisement heuristics
        if (!empty($settings['antispam_ads']) && $text !== '') {
            $adPatterns = [
                '/(?:earn|make)\s+\$?\d+\s*(?:daily|per\s+day|fast)/i',
                '/(?:crypto|forex|airdrop|free\s+usdt|double\s+your\s+money|dm\s+for\s+promo)/i',
                '/(?:اربح|ربح\s+يومي|استثمار\s+مضمون|توصيات\s+مضمونة|للاعلان\s+تواصل|للإعلان\s+تواصل|زيادة\s+متابعين)/u',
                '/(?:赚钱|日赚|加微信|免费领取)/u',
                '/(?:заработок|крипто|бесплатно|пиар\s+в\s+лс)/iu',
            ];
            $hits = 0;
            foreach ($adPatterns as $regex) {
                if (preg_match($regex, $text) === 1) {
                    $hits++;
                }
            }
            if ($hits >= 1 && (str_contains($text, 'http') || str_contains($text, 't.me/') || str_contains($text, '@') || $hits >= 2)) {
                return [
                    'triggered' => true,
                    'rule' => 'antispam_ads',
                    'action' => $action,
                    'mute_seconds' => $muteSeconds,
                    'reason' => 'promotional_spam',
                ];
            }
        }

        return null;
    }
}
