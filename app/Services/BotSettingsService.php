<?php

declare(strict_types=1);

namespace App\Services;

use App\Database\Database;

final class BotSettingsService
{
    private Database $db;

    public function __construct(Database $db)
    {
        $this->db = $db;
    }

    public function get(string $key, mixed $default = null): mixed
    {
        $row = $this->db->fetchOne(
            "SELECT `setting_value`, `value_type` FROM `bot_settings` WHERE `setting_key` = ?",
            [$key]
        );
        if ($row === null) {
            return $default;
        }
        $raw = (string) ($row['setting_value'] ?? '');
        return match ((string) $row['value_type']) {
            'bool' => $raw === '1' || strtolower($raw) === 'true',
            'int' => (int) $raw,
            'json' => json_decode($raw, true) ?? $default,
            default => $raw,
        };
    }

    public function set(string $key, mixed $value, string $type = 'string', ?int $updatedBy = null): void
    {
        $encoded = match ($type) {
            'bool' => $value ? '1' : '0',
            'int' => (string) (int) $value,
            'json' => json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}',
            default => (string) $value,
        };
        $this->db->execute("
            INSERT INTO `bot_settings` (`setting_key`, `setting_value`, `value_type`, `updated_by`)
            VALUES (?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE
                `setting_value` = VALUES(`setting_value`),
                `value_type` = VALUES(`value_type`),
                `updated_by` = VALUES(`updated_by`)
        ", [$key, $encoded, $type, $updatedBy]);
    }

    /** @return array{enabled: bool, url: string, username: string, labels: array<string, string>, show_in_start: bool} */
    public function devChannel(): array
    {
        $cfg = $this->get('dev_channel_json', []);
        if (!is_array($cfg)) {
            $cfg = [];
        }
        return [
            'enabled' => !empty($cfg['enabled']),
            'url' => (string) ($cfg['url'] ?? ''),
            'username' => (string) ($cfg['username'] ?? ''),
            'labels' => is_array($cfg['labels'] ?? null) ? $cfg['labels'] : [],
            'show_in_start' => !isset($cfg['show_in_start']) || !empty($cfg['show_in_start']),
        ];
    }

    public function isMaintenance(): bool
    {
        return (bool) $this->get('maintenance_mode', false);
    }

    public function welcomeImageEnabled(): bool
    {
        return (bool) $this->get('welcome_image_enabled', true);
    }

    public function welcomeImageFileId(): string
    {
        return (string) $this->get('welcome_image_file_id', '');
    }
}
