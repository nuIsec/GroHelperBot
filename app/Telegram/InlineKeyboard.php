<?php

declare(strict_types=1);

namespace App\Telegram;

/**
 * Clean, balanced Telegram InlineKeyboardMarkup builder.
 * Automatically validates callback_data stays within Telegram's 1..64 byte limit.
 */
final class InlineKeyboard
{
    /** @var array<int, array<int, array<string, mixed>>> */
    private array $rows = [];

    public static function make(): self
    {
        return new self();
    }

    public function row(array ...$buttons): self
    {
        $row = [];
        foreach ($buttons as $btn) {
            if ($btn !== []) {
                $row[] = $btn;
            }
        }
        if ($row !== []) {
            $this->rows[] = $row;
        }
        return $this;
    }

    /** @return array<string, mixed> */
    public static function callback(string $text, string $callbackData): array
    {
        $bytes = strlen($callbackData);
        if ($bytes < 1 || $bytes > 64) {
            throw new \InvalidArgumentException("Invalid callback_data byte length ({$bytes}): must be 1..64 bytes.");
        }
        return [
            'text' => $text,
            'callback_data' => $callbackData,
        ];
    }

    /** @return array<string, mixed> */
    public static function url(string $text, string $url): array
    {
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        if (!in_array($scheme, ['https', 'http', 'tg'], true)) {
            throw new \InvalidArgumentException('Button URL must use https, http, or tg scheme.');
        }
        return [
            'text' => $text,
            'url' => $url,
        ];
    }

    /** @return array<string, mixed> */
    public function backRow(string $label, string $callbackData): self
    {
        return $this->row(self::callback($label, $callbackData));
    }

    /**
     * Add a balanced pagination row (Prev / Page / Next).
     */
    public function paginationRow(int $page, int $totalPages, string $prefix, string $prevLabel = '‹', string $nextLabel = '›'): self
    {
        if ($totalPages <= 1) {
            return $this;
        }
        $buttons = [];
        if ($page > 1) {
            $buttons[] = self::callback($prevLabel, "{$prefix}:" . ($page - 1));
        }
        $buttons[] = self::callback("{$page}/{$totalPages}", 'noop');
        if ($page < $totalPages) {
            $buttons[] = self::callback($nextLabel, "{$prefix}:" . ($page + 1));
        }
        return $this->row(...$buttons);
    }

    /** @return array{inline_keyboard: array<int, array<int, array<string, mixed>>>} */
    public function toArray(): array
    {
        return ['inline_keyboard' => $this->rows];
    }
}
