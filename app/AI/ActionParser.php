<?php

declare(strict_types=1);

namespace App\AI;

/**
 * Strict schema parser for AI-generated JSON outputs.
 * Never trusts raw AI text directly; rejects unknown actions and invalid parameters.
 */
final class ActionParser
{
    public const ALLOWED_MOD_ACTIONS = [
        'none', 'warn', 'mute', 'unmute', 'ban', 'unban', 'kick', 'delete', 'restrict_links', 'restrict_media',
    ];

    public const ALLOWED_CONFIG_ACTIONS = [
        'media.block_photo' => ['table' => 'media', 'column' => 'block_photo'],
        'media.block_video' => ['table' => 'media', 'column' => 'block_video'],
        'media.block_animation' => ['table' => 'media', 'column' => 'block_animation'],
        'media.block_sticker' => ['table' => 'media', 'column' => 'block_sticker'],
        'media.block_document' => ['table' => 'media', 'column' => 'block_document'],
        'media.block_audio' => ['table' => 'media', 'column' => 'block_audio'],
        'media.block_voice' => ['table' => 'media', 'column' => 'block_voice'],
        'media.block_video_note' => ['table' => 'media', 'column' => 'block_video_note'],
        'media.block_contact' => ['table' => 'media', 'column' => 'block_contact'],
        'media.block_location' => ['table' => 'media', 'column' => 'block_location'],
        'media.block_poll' => ['table' => 'media', 'column' => 'block_poll'],
        'media.enabled' => ['table' => 'protection', 'column' => 'media_enabled'],
        'links.enabled' => ['table' => 'protection', 'column' => 'links_enabled'],
        'links.block_external_urls' => ['table' => 'links', 'column' => 'block_external_urls'],
        'links.block_tg_invites' => ['table' => 'links', 'column' => 'block_tg_invites'],
        'links.block_tg_channels' => ['table' => 'links', 'column' => 'block_tg_channels'],
        'links.block_tg_groups' => ['table' => 'links', 'column' => 'block_tg_groups'],
        'links.block_shorteners' => ['table' => 'links', 'column' => 'block_shorteners'],
        'captcha.enabled' => ['table' => 'captcha', 'column' => 'enabled'],
        'antispam.enabled' => ['table' => 'protection', 'column' => 'antispam_enabled'],
        'antiflood.enabled' => ['table' => 'protection', 'column' => 'antiflood_enabled'],
        'antiraid.enabled' => ['table' => 'protection', 'column' => 'antiraid_enabled'],
        'profanity.enabled' => ['table' => 'protection', 'column' => 'profanity_enabled'],
        'account.enabled' => ['table' => 'protection', 'column' => 'account_enabled'],
        'advanced.block_forwards' => ['table' => 'protection', 'column' => 'block_forwards'],
        'advanced.enabled' => ['table' => 'protection', 'column' => 'advanced_enabled'],
        'media.block_new_members' => ['table' => 'media', 'column' => 'block_new_members'],
    ];

    /**
     * Extract JSON object safely even if wrapped in markdown fences.
     * @return array<string, mixed>|null
     */
    public static function decodeJson(string $raw): ?array
    {
        $clean = trim($raw);
        if (str_starts_with($clean, '```')) {
            $clean = (string) preg_replace('/^```(?:json)?\s*|\s*```$/i', '', $clean);
        }
        $decoded = json_decode($clean, true);
        if (is_array($decoded)) {
            return $decoded;
        }
        if (preg_match('/\{.*\}/s', $clean, $m)) {
            $decoded = json_decode($m[0], true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }
        return null;
    }

    /**
     * @return array{violation: bool, category: string, confidence: float, reason: string}
     */
    public static function parseModerationVerdict(string $raw): array
    {
        $data = self::decodeJson($raw);
        if ($data === null) {
            return ['violation' => false, 'category' => 'none', 'confidence' => 0.0, 'reason' => 'invalid_ai_json'];
        }
        $violation = !empty($data['violation']);
        $category = preg_replace('/[^a-z_]/', '', strtolower((string) ($data['category'] ?? 'none'))) ?: 'none';
        $confidence = max(0.0, min(1.0, (float) ($data['confidence'] ?? 0.0)));
        $reason = mb_substr(trim((string) ($data['reason'] ?? '')), 0, 200);
        return ['violation' => $violation, 'category' => $category, 'confidence' => $confidence, 'reason' => $reason];
    }

    /**
     * @return array{action: string, duration_seconds: int|null, delete_target: bool, confidence: float, needs_clarification: bool, reply_hint: string}
     */
    public static function parseModeratorIntent(string $raw): array
    {
        $data = self::decodeJson($raw);
        if ($data === null) {
            return ['action' => 'none', 'duration_seconds' => null, 'delete_target' => false, 'confidence' => 0.0, 'needs_clarification' => false, 'reply_hint' => ''];
        }
        $action = strtolower(trim((string) ($data['action'] ?? 'none')));
        if (!in_array($action, self::ALLOWED_MOD_ACTIONS, true)) {
            $action = 'none';
        }
        $duration = isset($data['duration_seconds']) && is_numeric($data['duration_seconds'])
            ? max(60, min(365 * 86400, (int) $data['duration_seconds']))
            : null;
        return [
            'action' => $action,
            'duration_seconds' => $duration,
            'delete_target' => !isset($data['delete_target']) || !empty($data['delete_target']),
            'confidence' => max(0.0, min(1.0, (float) ($data['confidence'] ?? 0.0))),
            'needs_clarification' => !empty($data['needs_clarification']),
            'reply_hint' => mb_substr(trim((string) ($data['reply_hint'] ?? '')), 0, 200),
        ];
    }

    /**
     * @return array{intent: string, setting_key: string|null, value: int|null, table: string|null, column: string|null, label: string}
     */
    public static function parseConfigIntent(string $raw): array
    {
        $data = self::decodeJson($raw);
        if ($data === null) {
            return ['intent' => 'none', 'setting_key' => null, 'value' => null, 'table' => null, 'column' => null, 'label' => ''];
        }
        $settingKey = isset($data['setting_key']) ? strtolower(trim((string) $data['setting_key'])) : '';
        if (!isset(self::ALLOWED_CONFIG_ACTIONS[$settingKey])) {
            return ['intent' => 'none', 'setting_key' => null, 'value' => null, 'table' => null, 'column' => null, 'label' => ''];
        }
        $target = self::ALLOWED_CONFIG_ACTIONS[$settingKey];
        $val = isset($data['enable']) ? (!empty($data['enable']) ? 1 : 0) : null;
        if ($val === null) {
            return ['intent' => 'none', 'setting_key' => null, 'value' => null, 'table' => null, 'column' => null, 'label' => ''];
        }
        return [
            'intent' => 'update_setting',
            'setting_key' => $settingKey,
            'value' => $val,
            'table' => $target['table'],
            'column' => $target['column'],
            'label' => mb_substr(trim((string) ($data['label'] ?? $settingKey)), 0, 120),
        ];
    }
}
