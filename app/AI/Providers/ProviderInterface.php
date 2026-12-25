<?php

declare(strict_types=1);

namespace App\AI\Providers;

interface ProviderInterface
{
    public function code(): string;

    /**
     * @return array{ok: bool, text: string, model: string, latency_ms: int, error: string|null, rate_limited: bool}
     */
    public function complete(
        string $apiKey,
        string $model,
        string $systemPrompt,
        string $userPrompt,
        bool $expectJson = false,
        int $timeout = 20
    ): array;

    /**
     * @return array{ok: bool, error: string|null, model: string}
     */
    public function testKey(string $apiKey, string $model): array;
}
