<?php

declare(strict_types=1);

namespace App\AI;

use App\AI\Providers\ProviderInterface;
use App\Core\Encryption;
use App\Core\RateLimiter;
use App\Database\Database;

/**
 * Manages user-owned encrypted multi-provider API keys (Gemini, Groq, OpenRouter),
 * provider fallback routing, rate limiting, key testing, and zero-leak credential isolation.
 */
final class AIManager
{
    private Database $db;
    private Encryption $encryption;
    private RateLimiter $rateLimiter;
    /** @var array<string, ProviderInterface> */
    private array $providers;
    private int $timeout;

    /** @param array<string, ProviderInterface> $providers */
    public function __construct(Database $db, Encryption $encryption, RateLimiter $rateLimiter, array $providers, int $timeout = 20)
    {
        $this->db = $db;
        $this->encryption = $encryption;
        $this->rateLimiter = $rateLimiter;
        $this->providers = $providers;
        $this->timeout = $timeout;
    }

    /**
     * Save a new encrypted personal API key (never returned in plaintext again).
     *
     * @return array{ok: bool, id: int|null, last4: string|null, error: string|null}
     */
    public function addUserKey(int $ownerUserId, string $providerCode, string $plainKey, string $label = '', ?string $model = null, bool $testFirst = true, ?int $forcedTestOk = null): array
    {
        $providerCode = strtolower(trim($providerCode));
        if (!isset($this->providers[$providerCode])) {
            return ['ok' => false, 'id' => null, 'last4' => null, 'error' => 'Unsupported provider'];
        }
        $plainKey = trim($plainKey);
        if (strlen($plainKey) < 12) {
            return ['ok' => false, 'id' => null, 'last4' => null, 'error' => 'API key looks too short'];
        }

        $testOk = $forcedTestOk;
        if ($testFirst) {
            $test = $this->providers[$providerCode]->testKey($plainKey, (string) ($model ?? ''));
            $testOk = $test['ok'] ? 1 : 0;
            if (!$test['ok']) {
                return ['ok' => false, 'id' => null, 'last4' => null, 'error' => $test['error'] ?? 'Key validation failed'];
            }
        }

        $enc = $this->encryption->encrypt($plainKey);
        $hasDefault = (int) $this->db->scalar(
            "SELECT COUNT(*) FROM `ai_api_keys` WHERE `owner_user_id` = ? AND `is_default` = 1",
            [$ownerUserId]
        );
        $safeLabel = trim($label) !== '' ? mb_substr(trim($label), 0, 80) : ucfirst($providerCode) . ' ' . $enc['last4'];

        $this->db->execute("
            INSERT INTO `ai_api_keys`
            (`owner_user_id`, `provider_code`, `label`, `encrypted_key`, `key_iv`, `key_tag`, `key_last4`, `preferred_model`, `is_default`, `is_active`, `last_tested_at`, `last_test_ok`)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?, ?)
        ", [
            $ownerUserId,
            $providerCode,
            $safeLabel,
            $enc['ciphertext'],
            $enc['iv'],
            $enc['tag'],
            $enc['last4'],
            $model !== null && trim($model) !== '' ? mb_substr(trim($model), 0, 120) : null,
            $hasDefault === 0 ? 1 : 0,
            $testOk !== null ? gmdate('Y-m-d H:i:s') : null,
            $testOk,
        ]);

        $id = (int) $this->db->pdo()->lastInsertId();
        return ['ok' => true, 'id' => $id, 'last4' => $enc['last4'], 'error' => null];
    }

    /** @return array<int, array<string, mixed>> Strictly scoped to owner_user_id; never includes ciphertext! */
    public function listUserKeys(int $ownerUserId): array
    {
        return $this->db->fetchAll("
            SELECT `id`, `provider_code`, `label`, `key_last4`, `preferred_model`, `is_default`, `is_active`, `priority`, `rate_limit_per_min`, `last_tested_at`, `last_test_ok`, `failure_count`
            FROM `ai_api_keys`
            WHERE `owner_user_id` = ?
            ORDER BY `is_default` DESC, `priority` ASC, `id` DESC
        ", [$ownerUserId]);
    }

    public function deleteUserKey(int $ownerUserId, int $keyId): bool
    {
        return $this->db->execute(
            "DELETE FROM `ai_api_keys` WHERE `id` = ? AND `owner_user_id` = ?",
            [$keyId, $ownerUserId]
        ) > 0;
    }

    public function toggleUserKey(int $ownerUserId, int $keyId): bool
    {
        return $this->db->execute(
            "UPDATE `ai_api_keys` SET `is_active` = IF(`is_active` = 1, 0, 1) WHERE `id` = ? AND `owner_user_id` = ?",
            [$keyId, $ownerUserId]
        ) > 0;
    }

    public function setDefaultUserKey(int $ownerUserId, int $keyId): bool
    {
        return $this->db->transaction(function () use ($ownerUserId, $keyId): bool {
            $exists = $this->db->scalar(
                "SELECT `id` FROM `ai_api_keys` WHERE `id` = ? AND `owner_user_id` = ?",
                [$keyId, $ownerUserId]
            );
            if ($exists === false || $exists === null) {
                return false;
            }
            $this->db->execute("UPDATE `ai_api_keys` SET `is_default` = 0 WHERE `owner_user_id` = ?", [$ownerUserId]);
            $this->db->execute("UPDATE `ai_api_keys` SET `is_default` = 1 WHERE `id` = ? AND `owner_user_id` = ?", [$keyId, $ownerUserId]);
            return true;
        });
    }

    /** @return array{ok: bool, error: string|null, model: string, latency_ms: int} */
    public function testUserKey(int $ownerUserId, int $keyId): array
    {
        $row = $this->db->fetchOne(
            "SELECT * FROM `ai_api_keys` WHERE `id` = ? AND `owner_user_id` = ?",
            [$keyId, $ownerUserId]
        );
        if ($row === null) {
            return ['ok' => false, 'error' => 'Key not found', 'model' => '', 'latency_ms' => 0];
        }
        $provider = $this->providers[(string) $row['provider_code']] ?? null;
        if ($provider === null) {
            return ['ok' => false, 'error' => 'Provider unavailable', 'model' => '', 'latency_ms' => 0];
        }
        $plain = $this->encryption->decrypt((string) $row['encrypted_key'], (string) $row['key_iv'], (string) $row['key_tag']);
        $res = $provider->testKey($plain, (string) ($row['preferred_model'] ?? ''));

        $this->db->execute(
            "UPDATE `ai_api_keys` SET `last_tested_at` = UTC_TIMESTAMP(), `last_test_ok` = ?, `failure_count` = IF(?, 0, `failure_count` + 1) WHERE `id` = ?",
            [$res['ok'] ? 1 : 0, $res['ok'] ? 1 : 0, $keyId]
        );
        return $res;
    }

    /**
     * Encrypt a draft API key temporarily while the user picks and tests a model.
     *
     * @return array{ciphertext: string, iv: string, tag: string, last4: string}
     */
    public function encryptDraft(string $plainKey): array
    {
        return $this->encryption->encrypt(trim($plainKey));
    }

    /**
     * @param array<string, mixed> $enc
     */
    public function decryptDraft(array $enc): string
    {
        return $this->encryption->decrypt(
            (string) ($enc['ciphertext'] ?? ''),
            (string) ($enc['iv'] ?? ''),
            (string) ($enc['tag'] ?? '')
        );
    }

    /**
     * Fetch live available models from a provider API using a plaintext draft key.
     *
     * @return array{ok: bool, models: string[], error: string|null}
     */
    public function listModelsForDraft(string $providerCode, string $plainKey): array
    {
        $providerCode = strtolower(trim($providerCode));
        $provider = $this->providers[$providerCode] ?? null;
        if ($provider === null) {
            return ['ok' => false, 'models' => [], 'error' => 'Unsupported provider'];
        }
        $plainKey = trim($plainKey);
        if (strlen($plainKey) < 12) {
            return ['ok' => false, 'models' => [], 'error' => 'API key looks too short'];
        }
        return $provider->listModels($plainKey, min(15, $this->timeout));
    }

    /**
     * Test a specific model with a draft API key before saving it.
     *
     * @return array{ok: bool, error: string|null, model: string, latency_ms: int}
     */
    public function testDraftKey(string $providerCode, string $plainKey, string $model): array
    {
        $providerCode = strtolower(trim($providerCode));
        $provider = $this->providers[$providerCode] ?? null;
        if ($provider === null) {
            return ['ok' => false, 'error' => 'Unsupported provider', 'model' => $model, 'latency_ms' => 0];
        }
        return $provider->testKey(trim($plainKey), trim($model));
    }

    /**
     * Fetch live available models for an existing saved user key (owner-isolated).
     *
     * @return array{ok: bool, models: string[], provider: string, current_model: string, error: string|null}
     */
    public function listModelsForKey(int $ownerUserId, int $keyId): array
    {
        $row = $this->db->fetchOne(
            "SELECT * FROM `ai_api_keys` WHERE `id` = ? AND `owner_user_id` = ?",
            [$keyId, $ownerUserId]
        );
        if ($row === null) {
            return ['ok' => false, 'models' => [], 'provider' => '', 'current_model' => '', 'error' => 'Key not found'];
        }
        $providerCode = (string) $row['provider_code'];
        $provider = $this->providers[$providerCode] ?? null;
        if ($provider === null) {
            return ['ok' => false, 'models' => [], 'provider' => $providerCode, 'current_model' => (string) ($row['preferred_model'] ?? ''), 'error' => 'Provider unavailable'];
        }
        $plain = $this->encryption->decrypt((string) $row['encrypted_key'], (string) $row['key_iv'], (string) $row['key_tag']);
        $res = $provider->listModels($plain, min(15, $this->timeout));
        return [
            'ok' => $res['ok'],
            'models' => $res['models'],
            'provider' => $providerCode,
            'current_model' => (string) ($row['preferred_model'] ?? ''),
            'error' => $res['error'],
        ];
    }

    /**
     * Update preferred model for a saved key, optionally testing it first.
     *
     * @return array{ok: bool, error: string|null, model: string, latency_ms: int}
     */
    public function updateUserKeyModel(int $ownerUserId, int $keyId, string $model, bool $testFirst = true): array
    {
        $model = mb_substr(trim($model), 0, 120);
        if ($model === '') {
            return ['ok' => false, 'error' => 'Model name cannot be empty', 'model' => '', 'latency_ms' => 0];
        }
        $row = $this->db->fetchOne(
            "SELECT * FROM `ai_api_keys` WHERE `id` = ? AND `owner_user_id` = ?",
            [$keyId, $ownerUserId]
        );
        if ($row === null) {
            return ['ok' => false, 'error' => 'Key not found', 'model' => $model, 'latency_ms' => 0];
        }
        $provider = $this->providers[(string) $row['provider_code']] ?? null;
        if ($provider === null) {
            return ['ok' => false, 'error' => 'Provider unavailable', 'model' => $model, 'latency_ms' => 0];
        }

        $latency = 0;
        if ($testFirst) {
            $plain = $this->encryption->decrypt((string) $row['encrypted_key'], (string) $row['key_iv'], (string) $row['key_tag']);
            $test = $provider->testKey($plain, $model);
            $latency = $test['latency_ms'];
            if (!$test['ok']) {
                return ['ok' => false, 'error' => $test['error'] ?? 'Model test failed', 'model' => $model, 'latency_ms' => $latency];
            }
        }

        $this->db->execute(
            "UPDATE `ai_api_keys` SET `preferred_model` = ?, `last_tested_at` = UTC_TIMESTAMP(), `last_test_ok` = ?, `failure_count` = 0 WHERE `id` = ? AND `owner_user_id` = ?",
            [$model, $testFirst ? 1 : 1, $keyId, $ownerUserId]
        );
        return ['ok' => true, 'error' => null, 'model' => $model, 'latency_ms' => $latency];
    }

    /**
     * Save a draft key that was already verified (or user explicitly chose to save without passing test).
     *
     * @return array{ok: bool, id: int|null, last4: string|null, error: string|null}
     */
    public function saveVerifiedUserKey(int $ownerUserId, string $providerCode, string $plainKey, string $model, int $testOk = 1): array
    {
        return $this->addUserKey($ownerUserId, $providerCode, $plainKey, '', $model, false, $testOk);
    }

    /**
     * Complete a prompt using the authorized key owner's configured keys + fallback chain.
     *
     * @return array{ok: bool, text: string, provider: string, model: string, latency_ms: int, error: string|null}
     */
    public function completeForOwner(
        int $keyOwnerUserId,
        ?string $preferredProvider,
        ?string $preferredModel,
        string $systemPrompt,
        string $userPrompt,
        bool $expectJson = false
    ): array {
        $keys = $this->db->fetchAll("
            SELECT * FROM `ai_api_keys`
            WHERE `owner_user_id` = ? AND `is_active` = 1
            ORDER BY
                CASE WHEN `provider_code` = ? THEN 0 ELSE 1 END ASC,
                `is_default` DESC,
                `priority` ASC,
                `failure_count` ASC
        ", [$keyOwnerUserId, (string) $preferredProvider]);

        if ($keys === []) {
            return ['ok' => false, 'text' => '', 'provider' => '', 'model' => '', 'latency_ms' => 0, 'error' => 'No active AI API keys configured for this owner.'];
        }

        $lastError = 'All configured AI keys failed or hit rate limits.';
        foreach ($keys as $row) {
            $providerCode = (string) $row['provider_code'];
            $provider = $this->providers[$providerCode] ?? null;
            if ($provider === null) {
                continue;
            }
            $limit = max(1, (int) ($row['rate_limit_per_min'] ?? 20));
            if (!$this->rateLimiter->allow("ai_key:{$row['id']}", $limit, 60)) {
                $lastError = 'Rate limit reached for key #' . $row['id'];
                continue;
            }

            try {
                $plainKey = $this->encryption->decrypt((string) $row['encrypted_key'], (string) $row['key_iv'], (string) $row['key_tag']);
            } catch (\Throwable) {
                $lastError = 'Key decryption failed';
                continue;
            }

            $model = ($preferredProvider === $providerCode && $preferredModel !== null && trim($preferredModel) !== '')
                ? trim($preferredModel)
                : (string) ($row['preferred_model'] ?? '');

            $res = $provider->complete($plainKey, $model, $systemPrompt, $userPrompt, $expectJson, $this->timeout);
            if ($res['ok']) {
                $this->db->execute("UPDATE `ai_api_keys` SET `failure_count` = 0 WHERE `id` = ?", [$row['id']]);
                return [
                    'ok' => true,
                    'text' => $res['text'],
                    'provider' => $providerCode,
                    'model' => $res['model'],
                    'latency_ms' => $res['latency_ms'],
                    'error' => null,
                ];
            }

            $this->db->execute("UPDATE `ai_api_keys` SET `failure_count` = `failure_count` + 1 WHERE `id` = ?", [$row['id']]);
            $lastError = $res['error'] ?? $lastError;
        }

        return ['ok' => false, 'text' => '', 'provider' => '', 'model' => '', 'latency_ms' => 0, 'error' => $lastError];
    }

    /** @param array<string, mixed> $data */
    public function logDecision(int $chatId, ?int $userId, ?int $messageId, string $requestType, array $data): void
    {
        $this->db->execute("
            INSERT INTO `ai_moderation_logs`
            (`chat_id`, `user_id`, `message_id`, `provider_code`, `model`, `request_type`, `category`, `confidence`, `decision`, `action_taken`, `latency_ms`, `error_message`)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ", [
            $chatId,
            $userId,
            $messageId,
            (string) ($data['provider'] ?? ''),
            (string) ($data['model'] ?? ''),
            $requestType,
            isset($data['category']) ? mb_substr((string) $data['category'], 0, 64) : null,
            isset($data['confidence']) ? (float) $data['confidence'] : null,
            mb_substr((string) ($data['decision'] ?? 'none'), 0, 40),
            isset($data['action_taken']) ? mb_substr((string) $data['action_taken'], 0, 64) : null,
            (int) ($data['latency_ms'] ?? 0),
            isset($data['error']) ? mb_substr((string) $data['error'], 0, 255) : null,
        ]);
    }
}
