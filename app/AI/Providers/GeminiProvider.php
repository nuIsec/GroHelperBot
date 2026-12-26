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
        $r = $this->complete($apiKey, $useModel, 'Reply with OK only.', 'Ping', false, 15);
        return ['ok' => $r['ok'], 'error' => $r['error'], 'model' => $useModel, 'latency_ms' => $r['latency_ms']];
    }

    public function listModels(string $apiKey, int $timeout = 15): array
    {
        SecretMasker::register($apiKey);
        $url = $this->apiBase . '/models?pageSize=100';
        $res = $this->http->getJson($url, ['x-goog-api-key: ' . $apiKey], $timeout, 1);

        if ($res['status'] !== 200 || !is_array($res['json'])) {
            $err = is_array($res['json']) && isset($res['json']['error']['message'])
                ? SecretMasker::mask((string) $res['json']['error']['message'])
                : ($res['error'] ?? 'Failed to fetch Gemini models');
            return ['ok' => false, 'models' => [], 'error' => $err];
        }

        $items = $res['json']['models'] ?? [];
        if (!is_array($items)) {
            return ['ok' => false, 'models' => [], 'error' => 'Invalid models list response'];
        }

        $models = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $name = (string) ($item['name'] ?? '');
            $methods = $item['supportedGenerationMethods'] ?? [];
            if ($name === '' || !is_array($methods) || !in_array('generateContent', $methods, true)) {
                continue;
            }
            $id = str_starts_with($name, 'models/') ? substr($name, 7) : $name;
            // Skip embedding/tts/image-only/audio-only/vision-only specialized variants for moderation text tasks
            if (preg_match('/(embedding|imagen|veo|tts|audio|live|aqa|robotics|computer-use)/i', $id) === 1) {
                continue;
            }
            $models[] = $id;
        }

        $models = array_values(array_unique($models));
        usort($models, static function (string $a, string $b): int {
            $score = static function (string $m): int {
                $s = 50;
                if (str_contains($m, 'flash-lite')) {
                    $s -= 30;
                } elseif (str_contains($m, 'flash')) {
                    $s -= 20;
                } elseif (str_contains($m, 'pro')) {
                    $s -= 10;
                }
                if (str_contains($m, '3.5') || str_contains($m, '3-')) {
                    $s -= 15;
                } elseif (str_contains($m, '2.5')) {
                    $s -= 8;
                } elseif (str_contains($m, 'exp') || str_contains($m, 'preview')) {
                    $s += 12;
                }
                return $s;
            };
            $sa = $score($a);
            $sb = $score($b);
            return $sa !== $sb ? $sa <=> $sb : strcmp($a, $b);
        });

        if ($models === []) {
            return ['ok' => false, 'models' => [], 'error' => 'No generateContent models available for this key'];
        }

        return ['ok' => true, 'models' => array_slice($models, 0, 40), 'error' => null];
    }
}
