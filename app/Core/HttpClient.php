<?php

declare(strict_types=1);

namespace App\Core;

final class HttpClient
{
    private Logger $logger;

    public function __construct(Logger $logger)
    {
        $this->logger = $logger;
    }

    /**
     * @param string[] $headers
     * @return array{status: int, body: string, json: array<string, mixed>|null, error: string|null, retry_after: int|null}
     */
    public function request(
        string $method,
        string $url,
        ?string $body = null,
        array $headers = [],
        int $timeout = 15,
        int $maxRetries = 1
    ): array {
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        if ($scheme !== 'https' && $scheme !== 'http') {
            return ['status' => 0, 'body' => '', 'json' => null, 'error' => 'Unsupported URL scheme', 'retry_after' => null];
        }

        $attempt = 0;
        $lastResult = ['status' => 0, 'body' => '', 'json' => null, 'error' => 'No attempt executed', 'retry_after' => null];

        while ($attempt <= $maxRetries) {
            $attempt++;
            $ch = curl_init($url);
            if ($ch === false) {
                return ['status' => 0, 'body' => '', 'json' => null, 'error' => 'Failed to initialize cURL', 'retry_after' => null];
            }

            $responseHeaders = [];
            curl_setopt_array($ch, [
                CURLOPT_CUSTOMREQUEST => strtoupper($method),
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_HEADER => false,
                CURLOPT_TIMEOUT => $timeout,
                CURLOPT_CONNECTTIMEOUT => min(8, $timeout),
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_HEADERFUNCTION => static function ($curl, string $headerLine) use (&$responseHeaders): int {
                    $parts = explode(':', $headerLine, 2);
                    if (count($parts) === 2) {
                        $responseHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
                    }
                    return strlen($headerLine);
                },
            ]);

            if ($body !== null) {
                curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
            }

            $raw = curl_exec($ch);
            $errno = curl_errno($ch);
            $curlErr = curl_error($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);

            if ($errno !== 0 || $raw === false) {
                $lastResult = [
                    'status' => 0,
                    'body' => '',
                    'json' => null,
                    'error' => SecretMasker::mask("cURL error {$errno}: {$curlErr}"),
                    'retry_after' => null,
                ];
                if ($attempt <= $maxRetries) {
                    usleep(150000 * $attempt);
                    continue;
                }
                break;
            }

            $decoded = json_decode((string) $raw, true);
            $retryAfter = null;
            if (isset($responseHeaders['retry-after']) && is_numeric($responseHeaders['retry-after'])) {
                $retryAfter = (int) $responseHeaders['retry-after'];
            } elseif (is_array($decoded) && isset($decoded['parameters']['retry_after'])) {
                $retryAfter = (int) $decoded['parameters']['retry_after'];
            }

            $lastResult = [
                'status' => $status,
                'body' => (string) $raw,
                'json' => is_array($decoded) ? $decoded : null,
                'error' => $status >= 400 ? "HTTP {$status}" : null,
                'retry_after' => $retryAfter,
            ];

            // Retry once on transient 502/503/504 errors only (caller handles 429 pacing)
            if (in_array($status, [502, 503, 504], true) && $attempt <= $maxRetries) {
                usleep(200000 * $attempt);
                continue;
            }
            break;
        }

        if ($lastResult['status'] === 0 && $lastResult['error'] !== null) {
            $this->logger->warning('HTTP request failed', ['url' => $url, 'error' => $lastResult['error']]);
        }

        return $lastResult;
    }

    /**
     * @param array<string, mixed> $payload
     * @param string[] $headers
     * @return array{status: int, body: string, json: array<string, mixed>|null, error: string|null, retry_after: int|null}
     */
    public function postJson(string $url, array $payload, array $headers = [], int $timeout = 15, int $maxRetries = 1): array
    {
        $headers[] = 'Content-Type: application/json';
        $headers[] = 'Accept: application/json';
        $encoded = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return $this->request('POST', $url, $encoded !== false ? $encoded : '{}', $headers, $timeout, $maxRetries);
    }

    /**
     * @param string[] $headers
     * @return array{status: int, body: string, json: array<string, mixed>|null, error: string|null, retry_after: int|null}
     */
    public function getJson(string $url, array $headers = [], int $timeout = 15, int $maxRetries = 1): array
    {
        $headers[] = 'Accept: application/json';
        return $this->request('GET', $url, null, $headers, $timeout, $maxRetries);
    }
}

