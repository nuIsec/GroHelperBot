<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Database\Database;
use App\Languages\Translator;
use App\Security\Authorization;
use App\Telegram\BotApi;
use App\Telegram\InlineKeyboard;

/**
 * Enforces Mandatory Subscription before allowing ANY protected private bot feature.
 * Only channels/groups verified with bot_is_admin = 1 are active requirements.
 */
final class MandatorySubMiddleware
{
    private Database $db;
    private BotApi $api;
    private Authorization $auth;
    private Translator $translator;

    public function __construct(Database $db, BotApi $api, Authorization $auth, Translator $translator)
    {
        $this->db = $db;
        $this->api = $api;
        $this->auth = $auth;
        $this->translator = $translator;
    }

    public function isEnabled(): bool
    {
        $raw = $this->db->scalar(
            "SELECT `setting_value` FROM `bot_settings` WHERE `setting_key` = 'mandatory_sub_enabled'"
        );
        if ($raw === false || $raw === null) {
            return false;
        }
        $val = strtolower(trim((string) $raw));
        return $val === '1' || $val === 'true';
    }

    /**
     * Record user acknowledgment after opening a required external website link.
     */
    public function acknowledgeWebsite(int $userId, int $subId): bool
    {
        $exists = $this->db->scalar(
            "SELECT `id` FROM `mandatory_subscriptions` WHERE `id` = ? AND `source_type` = 'website' AND `is_active` = 1",
            [$subId]
        );
        if ($exists === false || $exists === null) {
            return false;
        }
        try {
            $this->db->execute(
                "INSERT IGNORE INTO `mandatory_sub_acks` (`user_id`, `sub_id`, `acked_at`) VALUES (?, ?, UTC_TIMESTAMP())",
                [$userId, $subId]
            );
            return true;
        } catch (\Throwable) {
            // Gracefully auto-create table if migration 006 has not yet been executed
            $this->ensureAckTable();
            $this->db->execute(
                "INSERT IGNORE INTO `mandatory_sub_acks` (`user_id`, `sub_id`, `acked_at`) VALUES (?, ?, UTC_TIMESTAMP())",
                [$userId, $subId]
            );
            return true;
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function activeSources(): array
    {
        return $this->db->fetchAll("
            SELECT * FROM `mandatory_subscriptions`
            WHERE `is_active` = 1
              AND (`source_type` = 'website' OR (`bot_is_admin` = 1 AND `is_verified` = 1 AND `chat_id` IS NOT NULL))
            ORDER BY `sort_order` ASC, `id` ASC
        ");
    }

    /**
     * @return array{passed: bool, missing: array<int, array<string, mixed>>, api_errors: int}
     */
    public function checkUser(int $userId): array
    {
        // Explicit super-admin exemption
        if ($this->auth->isSuperAdmin($userId)) {
            return ['passed' => true, 'missing' => [], 'api_errors' => 0];
        }
        if (!$this->isEnabled()) {
            return ['passed' => true, 'missing' => [], 'api_errors' => 0];
        }

        $sources = $this->activeSources();
        if ($sources === []) {
            return ['passed' => true, 'missing' => [], 'api_errors' => 0];
        }

        $ackedIds = $this->ackedWebsiteIds($userId);
        $missing = [];
        $apiErrors = 0;

        foreach ($sources as $src) {
            if ($src['source_type'] === 'website') {
                $sid = (int) $src['id'];
                if (!isset($ackedIds[$sid])) {
                    $missing[] = $src;
                }
                continue;
            }
            $chatId = (int) $src['chat_id'];
            $res = $this->api->getChatMember($chatId, $userId);
            if (!$res['ok'] || !is_array($res['result'])) {
                $apiErrors++;
                $missing[] = $src;
                continue;
            }
            $status = (string) ($res['result']['status'] ?? '');
            $isMember = in_array($status, ['creator', 'administrator', 'member'], true)
                || ($status === 'restricted' && !empty($res['result']['is_member']));

            if (!$isMember) {
                $missing[] = $src;
            }
        }

        return [
            'passed' => $missing === [],
            'missing' => $missing,
            'api_errors' => $apiErrors,
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $missing
     */
    public function sendGate(int $userId, string $lang, array $missing, ?int $editMessageId = null): void
    {
        $customJson = (string) ($this->db->scalar(
            "SELECT `setting_value` FROM `bot_settings` WHERE `setting_key` = 'mandatory_sub_message_json'"
        ) ?: '{}');
        $custom = json_decode($customJson, true);
        $text = (is_array($custom) && !empty($custom[$lang]))
            ? (string) $custom[$lang]
            : $this->translator->get('msub.gate_text', [], $lang);

        $kb = InlineKeyboard::make();
        foreach ($missing as $src) {
            $sid = (int) $src['id'];
            $url = (string) ($src['invite_url'] ?? '');
            if ($url === '' && !empty($src['username'])) {
                $url = 'https://t.me/' . ltrim((string) $src['username'], '@');
            }
            if ($src['source_type'] === 'website') {
                if ($url !== '') {
                    try {
                        $kb->row(
                            InlineKeyboard::url('🌐 ' . mb_substr((string) ($src['title'] ?: 'Website'), 0, 22), $url),
                            InlineKeyboard::callback($this->translator->get('msub.ack_web_btn', [], $lang), "msub:ack:{$sid}")
                        );
                    } catch (\InvalidArgumentException) {
                    }
                }
                continue;
            }
            if ($url !== '') {
                $icon = $src['source_type'] === 'group' ? '👥 ' : '📢 ';
                try {
                    $kb->row(InlineKeyboard::url($icon . mb_substr((string) ($src['title'] ?: $src['username']), 0, 32), $url));
                } catch (\InvalidArgumentException) {
                }
            }
        }
        $kb->row(InlineKeyboard::callback($this->translator->get('msub.verify_btn', [], $lang), 'msub:verify'));

        if ($editMessageId !== null) {
            $this->api->smartEdit($userId, $editMessageId, $text, $kb->toArray());
        } else {
            $this->api->sendMessage($userId, $text, $kb->toArray());
        }
    }

    /** @return array<int, bool> */
    private function ackedWebsiteIds(int $userId): array
    {
        try {
            $rows = $this->db->fetchAll("SELECT `sub_id` FROM `mandatory_sub_acks` WHERE `user_id` = ?", [$userId]);
        } catch (\Throwable) {
            $this->ensureAckTable();
            return [];
        }
        $map = [];
        foreach ($rows as $r) {
            $map[(int) $r['sub_id']] = true;
        }
        return $map;
    }

    private function ensureAckTable(): void
    {
        try {
            $this->db->pdo()->exec("
                CREATE TABLE IF NOT EXISTS `mandatory_sub_acks` (
                    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                    `user_id` BIGINT NOT NULL,
                    `sub_id` BIGINT UNSIGNED NOT NULL,
                    `acked_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (`id`),
                    UNIQUE KEY `uq_msub_ack_user_sub` (`user_id`, `sub_id`),
                    KEY `idx_msub_ack_sub` (`sub_id`),
                    CONSTRAINT `fk_msub_ack_sub`
                        FOREIGN KEY (`sub_id`) REFERENCES `mandatory_subscriptions` (`id`)
                        ON DELETE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            ");
        } catch (\Throwable) {
        }
    }
}
