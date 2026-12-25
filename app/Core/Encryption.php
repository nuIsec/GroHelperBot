<?php

declare(strict_types=1);

namespace App\Core;

use RuntimeException;

/**
 * AES-256-GCM authenticated encryption for user-owned AI API keys stored at rest.
 */
final class Encryption
{
    private const CIPHER = 'aes-256-gcm';
    private string $key;

    public function __construct(string $appKey)
    {
        $trimmed = trim($appKey);
        if ($trimmed === '') {
            throw new RuntimeException('APP_KEY must be configured in .env before encrypting credentials.');
        }

        if (str_starts_with($trimmed, 'base64:')) {
            $decoded = base64_decode(substr($trimmed, 7), true);
            if ($decoded === false || strlen($decoded) < 16) {
                throw new RuntimeException('APP_KEY base64 value is invalid.');
            }
            $this->key = hash('sha256', $decoded, true);
        } else {
            if (strlen($trimmed) < 16) {
                throw new RuntimeException('APP_KEY must be at least 16 characters long.');
            }
            $this->key = hash('sha256', $trimmed, true);
        }
    }

    /**
     * @return array{ciphertext: string, iv: string, tag: string, last4: string}
     */
    public function encrypt(string $plaintext): array
    {
        $plaintext = trim($plaintext);
        if ($plaintext === '') {
            throw new RuntimeException('Cannot encrypt empty credential.');
        }

        $ivLen = openssl_cipher_iv_length(self::CIPHER);
        $iv = random_bytes($ivLen !== false ? $ivLen : 12);
        $tag = '';
        $ciphertext = openssl_encrypt($plaintext, self::CIPHER, $this->key, OPENSSL_RAW_DATA, $iv, $tag);
        if ($ciphertext === false || $tag === '') {
            throw new RuntimeException('Failed to encrypt credential.');
        }

        $last4 = strlen($plaintext) >= 4 ? substr($plaintext, -4) : str_pad($plaintext, 4, '*');
        return [
            'ciphertext' => base64_encode($ciphertext),
            'iv' => base64_encode($iv),
            'tag' => base64_encode($tag),
            'last4' => $last4,
        ];
    }

    public function decrypt(string $ciphertextB64, string $ivB64, string $tagB64): string
    {
        $ciphertext = base64_decode($ciphertextB64, true);
        $iv = base64_decode($ivB64, true);
        $tag = base64_decode($tagB64, true);

        if ($ciphertext === false || $iv === false || $tag === false) {
            throw new RuntimeException('Corrupted encrypted credential payload.');
        }

        $plaintext = openssl_decrypt($ciphertext, self::CIPHER, $this->key, OPENSSL_RAW_DATA, $iv, $tag);
        if ($plaintext === false) {
            throw new RuntimeException('Credential decryption failed (check APP_KEY).');
        }

        return $plaintext;
    }

    public static function maskPreview(string $last4): string
    {
        $safe = preg_replace('/[^A-Za-z0-9\-_]/', '*', substr($last4, -4)) ?: '****';
        return '••••' . $safe;
    }
}
