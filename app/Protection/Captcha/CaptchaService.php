<?php

declare(strict_types=1);

namespace App\Protection\Captcha;

use App\Database\Database;
use App\Languages\Translator;
use App\Security\Authorization;
use App\Telegram\BotApi;
use App\Telegram\InlineKeyboard;
use PDOException;

/**
 * Multi-mode Join CAPTCHA system with database-enforced single active challenge guarantee.
 * Concurrent/duplicate join updates CANNOT create two active CAPTCHAs for the same (chat_id, user_id).
 */
final class CaptchaService
{
    private Database $db;
    private BotApi $api;
    private Translator $translator;
    private Authorization $auth;

    public function __construct(Database $db, BotApi $api, Translator $translator, Authorization $auth)
    {
        $this->db = $db;
        $this->api = $api;
        $this->translator = $translator;
        $this->auth = $auth;
    }

    /**
     * Issue a CAPTCHA challenge atomically. Returns true if a new challenge was sent, false if skipped or already active.
     */
    public function issueChallenge(int $chatId, int $userId, string $firstName, string $lang): bool
    {
        $settings = $this->db->fetchOne("SELECT * FROM `captcha_settings` WHERE `chat_id` = ?", [$chatId]);
        $protEnabled = (int) ($this->db->scalar("SELECT `captcha_enabled` FROM `protection_settings` WHERE `chat_id` = ?", [$chatId]) ?: 0);

        if ($settings === null || (empty($settings['enabled']) && $protEnabled === 0)) {
            return false;
        }
        if (!empty($settings['exempt_trusted']) && $this->auth->isExemptUser($chatId, $userId, 'captcha')) {
            return false;
        }

        // First expire any stale pending challenge for this member
        $this->db->execute("
            UPDATE `captcha_challenges`
            SET `status` = 'expired', `resolved_at` = UTC_TIMESTAMP()
            WHERE `chat_id` = ? AND `user_id` = ? AND `status` = 'pending' AND `expires_at` <= UTC_TIMESTAMP()
        ", [$chatId, $userId]);

        // Pre-check active challenge
        $existing = $this->db->fetchOne(
            "SELECT `id` FROM `captcha_challenges` WHERE `chat_id` = ? AND `user_id` = ? AND `status` = 'pending' LIMIT 1",
            [$chatId, $userId]
        );
        if ($existing !== null) {
            return false;
        }

        $mode = (string) ($settings['mode'] ?? 'math');
        $timeout = max(30, min(900, (int) ($settings['timeout_seconds'] ?? 120)));
        $maxAttempts = max(1, min(10, (int) ($settings['max_attempts'] ?? 3)));
        $challenge = $this->buildChallenge($mode, $settings, $lang);
        $challengeUid = bin2hex(random_bytes(8));
        $expiresAt = gmdate('Y-m-d H:i:s', time() + $timeout);
        $answerHash = hash('sha256', $challengeUid . ':' . mb_strtolower(trim($challenge['answer'])));

        // Atomic INSERT protected by UNIQUE KEY uq_captcha_active_member (chat_id, user_id, active_lock)
        try {
            $this->db->execute("
                INSERT INTO `captcha_challenges`
                (`challenge_uid`, `chat_id`, `user_id`, `mode`, `question_text`, `expected_answer_hash`, `options_json`, `attempts`, `max_attempts`, `status`, `expires_at`)
                VALUES (?, ?, ?, ?, ?, ?, ?, 0, ?, 'pending', ?)
            ", [
                $challengeUid,
                $chatId,
                $userId,
                $mode,
                $challenge['question'],
                $answerHash,
                json_encode($challenge['options'], JSON_UNESCAPED_UNICODE),
                $maxAttempts,
                $expiresAt,
            ]);
        } catch (PDOException $e) {
            // Duplicate key (SQLSTATE 23000 / MySQL 1062): another concurrent update already created the challenge
            if ($e->getCode() === '23000' || str_contains($e->getMessage(), '1062')) {
                return false;
            }
            throw $e;
        }

        // Restrict newcomer while verification is pending
        if (!empty($settings['restrict_until_verified'])) {
            $this->api->restrictChatMember($chatId, $userId, BotApi::mutedPermissions(), time() + $timeout + 30);
        }

        $mention = '<a href="tg://user?id=' . $userId . '">' . Translator::esc($firstName !== '' ? $firstName : (string) $userId) . '</a>';
        $customMsgs = json_decode((string) ($settings['custom_message_json'] ?? '{}'), true);
        $intro = (is_array($customMsgs) && !empty($customMsgs[$lang]))
            ? strtr((string) $customMsgs[$lang], ['{user}' => $mention, '{seconds}' => (string) $timeout])
            : $this->translator->get('captcha.prompt', ['user' => $mention, 'seconds' => $timeout], $lang);

        $text = $intro . "\n\n" . $challenge['question'];
        $kb = InlineKeyboard::make();

        if ($challenge['options'] !== []) {
            $row = [];
            foreach ($challenge['options'] as $opt) {
                $row[] = InlineKeyboard::callback((string) $opt['label'], "cap:{$challengeUid}:{$opt['value']}");
                if (count($row) === 2) {
                    $kb->row(...$row);
                    $row = [];
                }
            }
            if ($row !== []) {
                $kb->row(...$row);
            }
        }

        $res = $this->api->sendMessage($chatId, $text, $challenge['options'] !== [] ? $kb->toArray() : null, 'HTML');
        if ($res['ok'] && is_array($res['result']) && isset($res['result']['message_id'])) {
            $this->db->execute(
                "UPDATE `captcha_challenges` SET `message_id` = ? WHERE `challenge_uid` = ?",
                [(int) $res['result']['message_id'], $challengeUid]
            );
        }

        return true;
    }

    /**
     * Handle inline button callback answer for CAPTCHA.
     *
     * @return array{ok: bool, message: string, verified: bool}
     */
    public function verifyCallback(string $challengeUid, string $submittedValue, int $clickerUserId, string $lang): array
    {
        return $this->db->transaction(function () use ($challengeUid, $submittedValue, $clickerUserId, $lang): array {
            $row = $this->db->fetchOne(
                "SELECT * FROM `captcha_challenges` WHERE `challenge_uid` = ? FOR UPDATE",
                [$challengeUid]
            );
            if ($row === null || $row['status'] !== 'pending') {
                return ['ok' => false, 'message' => $this->translator->get('captcha.expired', [], $lang), 'verified' => false];
            }
            // Strictly deny other members clicking someone else's CAPTCHA
            if ((int) $row['user_id'] !== $clickerUserId) {
                return ['ok' => false, 'message' => $this->translator->get('captcha.not_yours', [], $lang), 'verified' => false];
            }

            $chatId = (int) $row['chat_id'];
            if (strtotime((string) $row['expires_at'] . ' UTC') <= time()) {
                $this->failChallenge($row, 'expired');
                return ['ok' => false, 'message' => $this->translator->get('captcha.expired', [], $lang), 'verified' => false];
            }

            $expectedHash = (string) $row['expected_answer_hash'];
            $actualHash = hash('sha256', $challengeUid . ':' . mb_strtolower(trim($submittedValue)));

            if (hash_equals($expectedHash, $actualHash)) {
                $this->db->execute(
                    "UPDATE `captcha_challenges` SET `status` = 'verified', `resolved_at` = UTC_TIMESTAMP() WHERE `id` = ?",
                    [$row['id']]
                );
                $this->api->restrictChatMember($chatId, $clickerUserId, BotApi::defaultMemberPermissions(), 0);
                if (!empty($row['message_id'])) {
                    $this->api->deleteMessage($chatId, (int) $row['message_id']);
                }
                return ['ok' => true, 'message' => $this->translator->get('captcha.verified', [], $lang), 'verified' => true];
            }

            $attempts = (int) $row['attempts'] + 1;
            $maxAttempts = (int) $row['max_attempts'];
            if ($attempts >= $maxAttempts) {
                $this->failChallenge($row, 'failed');
                return ['ok' => false, 'message' => $this->translator->get('captcha.failed', [], $lang), 'verified' => false];
            }

            $this->db->execute("UPDATE `captcha_challenges` SET `attempts` = ? WHERE `id` = ?", [$attempts, $row['id']]);
            return [
                'ok' => false,
                'message' => $this->translator->get('captcha.wrong_attempt', ['left' => $maxAttempts - $attempts], $lang),
                'verified' => false,
            ];
        });
    }

    /**
     * Handle typed text/digit/custom-question answer sent in the group while pending.
     */
    public function verifyTextAnswer(int $chatId, int $userId, int $messageId, string $text, string $lang): bool
    {
        $row = $this->db->fetchOne(
            "SELECT * FROM `captcha_challenges` WHERE `chat_id` = ? AND `user_id` = ? AND `status` = 'pending' LIMIT 1",
            [$chatId, $userId]
        );
        if ($row === null) {
            return false;
        }
        if (!in_array((string) $row['mode'], ['text', 'digits', 'custom_question', 'math'], true)) {
            return false;
        }

        // Remove raw verification attempt message to keep chat clean
        $this->api->deleteMessage($chatId, $messageId);
        $this->verifyCallback((string) $row['challenge_uid'], trim($text), $userId, $lang);
        return true;
    }

    public function hasPending(int $chatId, int $userId): bool
    {
        $id = $this->db->scalar(
            "SELECT `id` FROM `captcha_challenges` WHERE `chat_id` = ? AND `user_id` = ? AND `status` = 'pending' AND `expires_at` > UTC_TIMESTAMP() LIMIT 1",
            [$chatId, $userId]
        );
        return $id !== false && $id !== null;
    }

    /**
     * Worker job: enforce fail_action on expired pending CAPTCHAs.
     */
    public function processExpired(int $limit = 50): int
    {
        $rows = $this->db->fetchAll("
            SELECT * FROM `captcha_challenges`
            WHERE `status` = 'pending' AND `expires_at` <= UTC_TIMESTAMP()
            LIMIT ?
        ", [$limit]);

        foreach ($rows as $row) {
            $this->failChallenge($row, 'expired');
        }
        return count($rows);
    }

    /** @param array<string, mixed> $row */
    private function failChallenge(array $row, string $status): void
    {
        $chatId = (int) $row['chat_id'];
        $userId = (int) $row['user_id'];
        $this->db->execute(
            "UPDATE `captcha_challenges` SET `status` = ?, `resolved_at` = UTC_TIMESTAMP() WHERE `id` = ?",
            [$status, $row['id']]
        );
        $settings = $this->db->fetchOne("SELECT `fail_action`, `mute_duration_seconds`, `delete_on_resolve` FROM `captcha_settings` WHERE `chat_id` = ?", [$chatId]);
        $failAction = (string) ($settings['fail_action'] ?? 'kick');
        $muteSecs = (int) ($settings['mute_duration_seconds'] ?? 3600);

        if ($failAction === 'kick') {
            $this->api->kickChatMember($chatId, $userId);
        } elseif ($failAction === 'mute') {
            $this->api->restrictChatMember($chatId, $userId, BotApi::mutedPermissions(), time() + max(60, $muteSecs));
        }

        if (!empty($row['message_id']) && (!isset($settings['delete_on_resolve']) || !empty($settings['delete_on_resolve']))) {
            $this->api->deleteMessage($chatId, (int) $row['message_id']);
        }
    }

    /**
     * @param array<string, mixed> $settings
     * @return array{question: string, answer: string, options: array<int, array{label: string, value: string}>}
     */
    private function buildChallenge(string $mode, array $settings, string $lang): array
    {
        $btnLabels = json_decode((string) ($settings['button_label_json'] ?? '{}'), true);
        $defaultBtn = (is_array($btnLabels) && !empty($btnLabels[$lang]))
            ? (string) $btnLabels[$lang]
            : $this->translator->get('captcha.verify_btn', [], $lang);

        switch ($mode) {
            case 'button':
                return [
                    'question' => $this->translator->get('captcha.mode_button_q', [], $lang),
                    'answer' => 'human_ok',
                    'options' => [['label' => $defaultBtn, 'value' => 'human_ok']],
                ];

            case 'digits':
                $code = (string) random_int(1000, 9999);
                return [
                    'question' => $this->translator->get('captcha.mode_digits_q', ['code' => $code], $lang),
                    'answer' => $code,
                    'options' => [],
                ];

            case 'text':
                $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
                $code = '';
                for ($i = 0; $i < 5; $i++) {
                    $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
                }
                return [
                    'question' => $this->translator->get('captcha.mode_text_q', ['code' => $code], $lang),
                    'answer' => $code,
                    'options' => [],
                ];

            case 'multiple_choice':
                $choices = [
                    ['label' => '🍎', 'value' => 'apple'],
                    ['label' => '🚗', 'value' => 'car'],
                    ['label' => '⭐', 'value' => 'star'],
                    ['label' => '🔑', 'value' => 'key'],
                ];
                $pick = $choices[random_int(0, count($choices) - 1)];
                shuffle($choices);
                return [
                    'question' => $this->translator->get('captcha.mode_choice_q', ['target' => $pick['label']], $lang),
                    'answer' => $pick['value'],
                    'options' => $choices,
                ];

            case 'custom_question':
                $q = trim((string) ($settings['custom_question'] ?? ''));
                $a = trim((string) ($settings['custom_answer'] ?? ''));
                if ($q !== '' && $a !== '') {
                    return ['question' => Translator::esc($q), 'answer' => $a, 'options' => []];
                }
                // Fall back to math if custom question not yet configured
                return $this->buildMathChallenge($lang);

            case 'math':
            default:
                return $this->buildMathChallenge($lang);
        }
    }

    /** @return array{question: string, answer: string, options: array<int, array{label: string, value: string}>} */
    private function buildMathChallenge(string $lang): array
    {
        $a = random_int(2, 15);
        $b = random_int(1, 12);
        $sum = $a + $b;
        $values = [$sum];
        while (count($values) < 4) {
            $wrong = $sum + random_int(-6, 6);
            if ($wrong > 0 && !in_array($wrong, $values, true)) {
                $values[] = $wrong;
            }
        }
        shuffle($values);
        $options = array_map(static fn(int $v): array => ['label' => (string) $v, 'value' => (string) $v], $values);
        return [
            'question' => $this->translator->get('captcha.mode_math_q', ['expr' => "{$a} + {$b}"], $lang),
            'answer' => (string) $sum,
            'options' => $options,
        ];
    }
}
