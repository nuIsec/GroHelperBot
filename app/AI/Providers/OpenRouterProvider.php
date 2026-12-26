<?php

declare(strict_types=1);

namespace App\AI\Providers;

use App\Core\HttpClient;
use App\Core\SecretMasker;

final class OpenRouterProvider implements ProviderInterface
{
    private HttpClient $http;
    private string $apiBase;
    private string $defaultModel;
    private string $appTitle;
    private string $appUrl;

    public function __construct(HttpClient $http, string $apiBase, string $defaultModel, string $appTitle, string $appUrl)
    {
        $this->http = $http;
        $this->apiBase = rtrim($apiBase, '/');
        $this->defaultModel = $defaultModel;
        $this->appTitle = $appTitle;
        $this->appUrl = $appUrl;
    }

    public function code(): string
    {
        return 'openrouter';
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

        $headers = [
            'Authorization: Bearer ' . $apiKey,
            'X-Title: ' . $this->appTitle,
            'HTTP-Referer: ' . $this->appUrl,
        ];

        $start = microtime(true);
        $res = $this->http->postJson($url, $payload, $headers, $timeout, 1);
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
            : ($res['error'] ?? 'Empty OpenRouter response');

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
        $headers = [
            'Authorization: Bearer ' . $apiKey,
            'X-Title: ' . $this->appTitle,
            'HTTP-Referer: ' . $this->appUrl,
        ];
        $res = $this->http->getJson($url, $headers, $timeout, 1);

        if ($res['status'] !== 200 || !is_array($res['json'])) {
            $err = is_array($res['json']) && isset($res['json']['error']['message'])
                ? SecretMasker::mask((string) $res['json']['error']['message'])
                : ($res['error'] ?? 'Failed to fetch OpenRouter models');
            return ['ok' => false, 'models' => [], 'error' => $err];
        }

        $items = $res['json']['data'] ?? [];
        if (!is_array($items)) {
            return ['ok' => false, 'models' => [], 'error' => 'Invalid OpenRouter models response'];
        }

        $free = [];
        $popular = [];
        $others = [];

        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $id = (string) ($item['id'] ?? '');
            if ($id === '' || str_contains($id, ':extended')) {
                continue;
            }
            // Skip pure image/audio/embedding endpoints
            if (preg_match('/(whisper|tts|embedding|image|flux|dall-e|moderation)/i', $id) === 1) {
                continue;
            }
            $promptPrice = isset($item['pricing']['prompt']) ? (string) $item['pricing']['prompt'] : '';
            if (str_ends_with($id, ':free') || $promptPrice === '0') {
                $free[] = $id;
            } elseif (preg_match('~^(openai/gpt-4o-mini|openai/gpt-4\.1-mini|google/gemini|anthropic/claude|meta-llama/llama-3\.3|deepseek/deepseek-chat|qwen/qwen)~i', $id) === 1) {
                $popular[] = $id;
            } else {
                $others[] = $id;
            }
        }

        sort($free);
        sort($popular);
        sort($others);

        // Prioritize free and fast popular models first so users immediately see usable options
        $merged = array_values(array_unique(array_merge(
            array_slice($free, 0, 18),
            array_slice($popular, 0, 18),
            array_slice($others, 0, 12)
        )));

        if ($merged === []) {
            return ['ok' => false, 'models' => [], 'error' => 'No models available on OpenRouter'];
        }

        return ['ok' => true, 'models' => array_slice($merged, 0, 48), 'error' => null];
    }
}
