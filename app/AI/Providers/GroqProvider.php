<?php

declare(strict_types=1);

namespace App\AI\Providers;

use App\Core\HttpClient;
use App\Core\SecretMasker;

final class GroqProvider implements ProviderInterface
{
    private HttpClient $http;
    private string $apiBase;
    private string $defaultModel;

    public function __construct(HttpClient $http, string $apiBase, string $defaultModel)
    {
        $this->http = $http;
        $this->apiBase = rtrim($apiBase, '/');
        $this->defaultModel = $defaultModel;
    }

    public function code(): string
    {
        return 'groq';
    }

    public function complete(string $apiKey, string $model, string $systemPrompt, string $userPrompt, bool $expectJson = false, int $timeout = 20): array
    {
        SecretMasker::register($apiKey);
        $useModel = trim($model) !== '' ? trim($model) : $this->defaultModel;
        $url = $this->apiBase . '/chat/completions';

        $payload = [
            'model' => $useModel,
            'messages' => [
                ['role' => 'system', 'content' => $systemPrompt],
                ['role' => 'user', 'content' => $userPrompt],
            ],
            'temperature' => $expectJson ? 0.1 : 0.6,
        ];
        if ($expectJson) {
            $payload['response_format'] = ['type' => 'json_object'];
        }

        $start = microtime(true);
        $res = $this->http->postJson($url, $payload, ['Authorization: Bearer ' . $apiKey], $timeout, 1);
        $latency = (int) round((microtime(true) - $start) * 1000);

        if ($res['status'] === 429) {
            return ['ok' => false, 'text' => '', 'model' => $useModel, 'latency_ms' => $latency, 'error' => 'Rate limited', 'rate_limited' => true];
        }

        $text = '';
        if ($res['status'] === 200 && is_array($res['json'])) {
            $text = (string) ($res['json']['choices'][0]['message']['content'] ?? '');
        }
        if ($text !== '') {
            return ['ok' => true, 'text' => $text, 'model' => $useModel, 'latency_ms' => $latency, 'error' => null, 'rate_limited' => false];
        }

        $errMsg = is_array($res['json']) && isset($res['json']['error']['message'])
            ? SecretMasker::mask((string) $res['json']['error']['message'])
            : ($res['error'] ?? 'Empty Groq response');

        return ['ok' => false, 'text' => '', 'model' => $useModel, 'latency_ms' => $latency, 'error' => $errMsg, 'rate_limited' => false];
    }

    public function testKey(string $apiKey, string $model): array
    {
        $useModel = trim($model) !== '' ? trim($model) : $this->defaultModel;
        $r = $this->complete($apiKey, $useModel, 'Reply with OK only.', 'Ping', false, 15);
        return ['ok' => $r['ok'], 'error' => $r['error'], 'model' => $useModel, 'latency_ms' => $r['latency_ms']];
    }

    public function listModels(string $apiKey, int $timeout = 15): array
    {
        SecretMasker::register($apiKey);
        $url = $this->apiBase . '/models';
        $res = $this->http->getJson($url, ['Authorization: Bearer ' . $apiKey], $timeout, 1);

        if ($res['status'] !== 200 || !is_array($res['json'])) {
            $err = is_array($res['json']) && isset($res['json']['error']['message'])
                ? SecretMasker::mask((string) $res['json']['error']['message'])
                : ($res['error'] ?? 'Failed to fetch Groq models');
            return ['ok' => false, 'models' => [], 'error' => $err];
        }

        $items = $res['json']['data'] ?? [];
        if (!is_array($items)) {
            return ['ok' => false, 'models' => [], 'error' => 'Invalid Groq models response'];
        }

        $models = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $id = (string) ($item['id'] ?? '');
            if ($id === '' || (isset($item['active']) && $item['active'] === false)) {
                continue;
            }
            // Skip audio transcription, TTS, safeguard/prompt-guard, or compound non-standard models
            if (preg_match('/(whisper|playai|tts|guard|distil-whisper|orpheus)/i', $id) === 1) {
                continue;
            }
            $models[] = $id;
        }

        $models = array_values(array_unique($models));
        usort($models, static function (string $a, string $b): int {
            $score = static function (string $m): int {
                $s = 50;
                if (str_contains($m, 'llama-3.3-70b')) {
                    $s -= 30;
                } elseif (str_contains($m, 'llama-3.1-8b') || str_contains($m, 'llama-4')) {
                    $s -= 25;
                } elseif (str_contains($m, 'qwen') || str_contains($m, 'gemma') || str_contains($m, 'gpt-oss')) {
                    $s -= 15;
                } elseif (str_contains($m, 'llama')) {
                    $s -= 10;
                }
                return $s;
            };
            $sa = $score($a);
            $sb = $score($b);
            return $sa !== $sb ? $sa <=> $sb : strcmp($a, $b);
        });

        if ($models === []) {
            return ['ok' => false, 'models' => [], 'error' => 'No active chat models available for this Groq key'];
        }

        return ['ok' => true, 'models' => array_slice($models, 0, 40), 'error' => null];
    }
}
