<?php

declare(strict_types=1);

namespace App\AI\Providers;

use App\Core\HttpClient;
use App\Core\SecretMasker;

final class GeminiProvider implements ProviderInterface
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
        return 'gemini';
    }

    public function complete(string $apiKey, string $model, string $systemPrompt, string $userPrompt, bool $expectJson = false, int $timeout = 20): array
    {
        SecretMasker::register($apiKey);
        $useModel = trim($model) !== '' ? trim($model) : $this->defaultModel;
        $url = $this->apiBase . '/models/' . rawurlencode($useModel) . ':generateContent';

        $genConfig = ['temperature' => $expectJson ? 0.1 : 0.6];
        if ($expectJson) {
            $genConfig['responseMimeType'] = 'application/json';
        }

        $payload = [
            'systemInstruction' => ['parts' => [['text' => $systemPrompt]]],
            'contents' => [['role' => 'user', 'parts' => [['text' => $userPrompt]]]],
            'generationConfig' => $genConfig,
        ];

        $start = microtime(true);
        $res = $this->http->postJson($url, $payload, ['x-goog-api-key: ' . $apiKey], $timeout, 1);
        $latency = (int) round((microtime(true) - $start) * 1000);

        if ($res['status'] === 429) {
            return ['ok' => false, 'text' => '', 'model' => $useModel, 'latency_ms' => $latency, 'error' => 'Rate limited', 'rate_limited' => true];
        }

        $text = '';
        if ($res['status'] === 200 && is_array($res['json'])) {
            $text = (string) ($res['json']['candidates'][0]['content']['parts'][0]['text'] ?? '');
        }

        if ($text !== '') {
            return ['ok' => true, 'text' => $text, 'model' => $useModel, 'latency_ms' => $latency, 'error' => null, 'rate_limited' => false];
        }

        $errMsg = is_array($res['json']) && isset($res['json']['error']['message'])
            ? SecretMasker::mask((string) $res['json']['error']['message'])
            : ($res['error'] ?? 'Empty Gemini response');

        return ['ok' => false, 'text' => '', 'model' => $useModel, 'latency_ms' => $latency, 'error' => $errMsg, 'rate_limited' => false];
    }

    public function testKey(string $apiKey, string $model): array
    {
        $useModel = trim($model) !== '' ? trim($model) : $this->defaultModel;
        $r = $this->complete($apiKey, $useModel, 'Reply with OK only.', 'Ping', false, 12);
        return ['ok' => $r['ok'], 'error' => $r['error'], 'model' => $useModel];
    }
}
