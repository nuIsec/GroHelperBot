<?php

declare(strict_types=1);

namespace App\Protection\MediaProtection;

use App\Database\Database;
use App\Telegram\UpdateContext;

/**
 * Independent Media Protection module supporting all 11 Telegram media types.
 * Strictly reads media_enabled and each individual block_* flag fresh from MySQL.
 * If disabled, NEVER deletes, warns, or mutes for media.
 */
final class MediaProtection
{
    private const TYPE_COLUMN_MAP = [
        'photo' => 'block_photo',
        'video' => 'block_video',
        'animation' => 'block_animation',
        'sticker' => 'block_sticker',
        'document' => 'block_document',
        'audio' => 'block_audio',
        'voice' => 'block_voice',
        'video_note' => 'block_video_note',
        'contact' => 'block_contact',
        'location' => 'block_location',
        'poll' => 'block_poll',
    ];

    private Database $db;

    public function __construct(Database $db)
    {
        $this->db = $db;
    }

    /**
     * @param array<string, mixed> $settings Fresh protection_settings row
     * @return array{triggered: bool, rule: string, action: string, mute_seconds: int, reason: string}|null
     */
    public function evaluate(UpdateContext $ctx, array $settings): ?array
    {
        // Strict guard: disabled media module NEVER moderates
        if (empty($settings['media_enabled'])) {
            return null;
        }

        $mediaType = $ctx->getMediaType();
        $chatId = $ctx->getChatId();
        if ($mediaType === null || $chatId === null) {
            return null;
        }

        $column = self::TYPE_COLUMN_MAP[$mediaType] ?? null;
        if ($column === null) {
            return null;
        }

        $mediaCfg = $this->db->fetchOne("SELECT * FROM `media_protection_settings` WHERE `chat_id` = ?", [$chatId]);
        if ($mediaCfg === null) {
            return null;
        }

        // Only trigger when THIS specific media type is explicitly enabled (1)
        if (empty($mediaCfg[$column])) {
            return null;
        }

        return [
            'triggered' => true,
            'rule' => 'media_' . $mediaType,
            'action' => (string) ($mediaCfg['action'] ?? 'delete'),
            'mute_seconds' => (int) ($mediaCfg['mute_seconds'] ?? 1800),
            'reason' => "blocked_{$mediaType}",
        ];
    }
}
