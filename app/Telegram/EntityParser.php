<?php

declare(strict_types=1);

namespace App\Telegram;

/**
 * Extracts Telegram message entities accurately using UTF-16 code-unit offsets.
 */
final class EntityParser
{
    /**
     * @param array<string, mixed> $message
     * @return array{urls: string[], mentions: string[], text_mentions: int[], commands: string[]}
     */
    public static function extract(array $message): array
    {
        $urls = [];
        $mentions = [];
        $textMentions = [];
        $commands = [];

        $sources = [
            [(string) ($message['text'] ?? ''), (array) ($message['entities'] ?? [])],
            [(string) ($message['caption'] ?? ''), (array) ($message['caption_entities'] ?? [])],
        ];

        foreach ($sources as [$text, $entities]) {
            if ($text === '' && $entities === []) {
                continue;
            }
            $utf16 = mb_convert_encoding($text, 'UTF-16BE', 'UTF-8');

            foreach ($entities as $entity) {
                if (!is_array($entity)) {
                    continue;
                }
                $type = (string) ($entity['type'] ?? '');
                $offset = (int) ($entity['offset'] ?? 0);
                $length = (int) ($entity['length'] ?? 0);
                $slice = '';
                if ($length > 0 && $utf16 !== false) {
                    $rawSlice = substr($utf16, $offset * 2, $length * 2);
                    $slice = $rawSlice !== false ? (string) mb_convert_encoding($rawSlice, 'UTF-8', 'UTF-16BE') : '';
                }

                switch ($type) {
                    case 'url':
                        if ($slice !== '') {
                            $urls[] = $slice;
                        }
                        break;
                    case 'text_link':
                        if (!empty($entity['url'])) {
                            $urls[] = (string) $entity['url'];
                        }
                        break;
                    case 'mention':
                        if ($slice !== '') {
                            $mentions[] = $slice;
                        }
                        break;
                    case 'text_mention':
                        if (isset($entity['user']['id'])) {
                            $textMentions[] = (int) $entity['user']['id'];
                        }
                        break;
                    case 'bot_command':
                        if ($slice !== '') {
                            $commands[] = $slice;
                        }
                        break;
                }
            }

            // Fallback regex capture for plain t.me / http(s) / bare domains not wrapped in entities
            if ($text !== '' && preg_match_all('~(?:https?://|www\.|t\.me/|telegram\.me/|telegram\.dog/)[A-Za-z0-9\-._~:/?#\[\]@!$&\'()*+,;=%]+~iu', $text, $matches)) {
                foreach ($matches[0] as $found) {
                    $urls[] = $found;
                }
            }
        }

        // Check reply_markup inline button URLs if present on forwarded posts
        if (isset($message['reply_markup']['inline_keyboard']) && is_array($message['reply_markup']['inline_keyboard'])) {
            foreach ($message['reply_markup']['inline_keyboard'] as $row) {
                if (!is_array($row)) {
                    continue;
                }
                foreach ($row as $btn) {
                    if (is_array($btn) && !empty($btn['url'])) {
                        $urls[] = (string) $btn['url'];
                    }
                }
            }
        }

        return [
            'urls' => array_values(array_unique($urls)),
            'mentions' => array_values(array_unique($mentions)),
            'text_mentions' => array_values(array_unique($textMentions)),
            'commands' => array_values(array_unique($commands)),
        ];
    }

    /**
     * Classify a URL string for independent link protection controls.
     *
     * @param string[] $shorteners
     * @return array{host: string, category: string, is_shortener: bool, is_suspicious_redirect: bool}
     */
    public static function classifyUrl(string $rawUrl, array $shorteners = []): array
    {
        $url = trim($rawUrl);
        if (!preg_match('~^https?://~i', $url)) {
            $url = 'https://' . ltrim($url, '/');
        }
        $parts = parse_url($url);
        $host = strtolower((string) ($parts['host'] ?? ''));
        $host = ltrim($host, 'www.');
        $path = (string) ($parts['path'] ?? '');
        $query = (string) ($parts['query'] ?? '');

        $isShortener = false;
        foreach ($shorteners as $shortener) {
            $s = strtolower($shortener);
            if ($host === $s || str_ends_with($host, '.' . $s)) {
                $isShortener = true;
                break;
            }
        }

        $isRedirect = (bool) preg_match('/(?:redirect|url|goto|next|dest|target|out)=https?(?:%3A|:)/i', $query)
            || (bool) preg_match('/^\/(?:go|out|r|redirect|away)\//i', $path);

        if (in_array($host, ['t.me', 'telegram.me', 'telegram.dog'], true)) {
            if (preg_match('~^/(?:\+|joinchat/)~i', $path)) {
                return ['host' => $host, 'category' => 'tg_invite', 'is_shortener' => false, 'is_suspicious_redirect' => $isRedirect];
            }
            return ['host' => $host, 'category' => 'tg_link', 'is_shortener' => false, 'is_suspicious_redirect' => $isRedirect];
        }

        return [
            'host' => $host,
            'category' => $isShortener ? 'shortener' : 'external',
            'is_shortener' => $isShortener,
            'is_suspicious_redirect' => $isRedirect,
        ];
    }
}
