<?php

declare(strict_types=1);

namespace App\Languages;

final class Translator
{
    public const SUPPORTED = ['ar', 'en', 'es', 'zh', 'ru'];
    public const DEFAULT_LANG = 'ar';

    private string $langDir;
    /** @var array<string, array<string, string>> */
    private array $cache = [];

    public function __construct(string $langDir)
    {
        $this->langDir = rtrim($langDir, DIRECTORY_SEPARATOR);
    }

    public function normalize(?string $lang): string
    {
        $code = strtolower(trim((string) $lang));
        return in_array($code, self::SUPPORTED, true) ? $code : self::DEFAULT_LANG;
    }

    public function isRtl(string $lang): bool
    {
        return $this->normalize($lang) === 'ar';
    }

    /**
     * @param array<string, string|int|float> $params
     */
    public function get(string $key, array $params = [], ?string $lang = null): string
    {
        $code = $this->normalize($lang);
        $messages = $this->load($code);
        $text = $messages[$key] ?? ($this->load(self::DEFAULT_LANG)[$key] ?? $key);

        if ($params !== []) {
            $replacements = [];
            foreach ($params as $k => $v) {
                $replacements['{' . $k . '}'] = (string) $v;
            }
            $text = strtr($text, $replacements);
        }

        return $text;
    }

    /**
     * Escape untrusted text safely for Telegram HTML parse_mode.
     */
    public static function esc(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** @return array<string, string> */
    public function load(string $lang): array
    {
        $code = $this->normalize($lang);
        if (isset($this->cache[$code])) {
            return $this->cache[$code];
        }

        $file = $this->langDir . DIRECTORY_SEPARATOR . $code . '.php';
        if (is_file($file)) {
            $loaded = require $file;
            if (is_array($loaded)) {
                $this->cache[$code] = $loaded;
                return $loaded;
            }
        }

        $this->cache[$code] = [];
        return [];
    }
}
