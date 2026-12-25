<?php

declare(strict_types=1);

namespace App\Protection\LinkProtection;

use App\Database\Database;
use App\Telegram\EntityParser;
use App\Telegram\UpdateContext;

/**
 * Independent Link Protection module with UTF-16 entity parsing,
 * allowlist/blocklist domains, shorteners, suspicious redirects, and Telegram invite links.
 */
final class LinkProtection
{
    private Database $db;
    /** @var string[] */
    private array $shorteners;

    /** @param string[] $shorteners */
    public function __construct(Database $db, array $shorteners)
    {
        $this->db = $db;
        $this->shorteners = $shorteners;
    }

    /**
     * @param array<string, mixed> $settings
     * @return array{triggered: bool, rule: string, action: string, mute_seconds: int, reason: string}|null
     */
    public function evaluate(UpdateContext $ctx, array $settings): ?array
    {
        // Strict guard: disabled module NEVER moderates
        if (empty($settings['links_enabled'])) {
            return null;
        }
        $chatId = $ctx->getChatId();
        if ($chatId === null || $ctx->message === null) {
            return null;
        }

        $entities = EntityParser::extract($ctx->message);
        if ($entities['urls'] === []) {
            return null;
        }

        $linkCfg = $this->db->fetchOne("SELECT * FROM `link_protection_settings` WHERE `chat_id` = ?", [$chatId]);
        if ($linkCfg === null) {
            return null;
        }

        $allowed = array_column(
            $this->db->fetchAll("SELECT `domain` FROM `allowed_domains` WHERE `chat_id` = ?", [$chatId]),
            'domain'
        );
        $blocked = array_column(
            $this->db->fetchAll("SELECT `domain` FROM `blocked_domains` WHERE `chat_id` = ?", [$chatId]),
            'domain'
        );

        $action = (string) ($linkCfg['action'] ?? 'delete');
        $muteSeconds = (int) ($linkCfg['mute_seconds'] ?? 3600);

        foreach ($entities['urls'] as $rawUrl) {
            $info = EntityParser::classifyUrl($rawUrl, $this->shorteners);
            $host = $info['host'];
            if ($host === '') {
                continue;
            }

            // Explicit allowlist always wins
            if ($this->domainMatches($host, $allowed)) {
                continue;
            }
            // Explicit blocklist always blocks when Links module is enabled
            if ($this->domainMatches($host, $blocked)) {
                return ['triggered' => true, 'rule' => 'link_blocked_domain', 'action' => $action, 'mute_seconds' => $muteSeconds, 'reason' => 'blocked_domain'];
            }
            if ($info['is_suspicious_redirect'] && !empty($linkCfg['block_suspicious_redirects'])) {
                return ['triggered' => true, 'rule' => 'link_redirect', 'action' => $action, 'mute_seconds' => $muteSeconds, 'reason' => 'suspicious_redirect'];
            }
            if ($info['is_shortener'] && !empty($linkCfg['block_shorteners'])) {
                return ['triggered' => true, 'rule' => 'link_shortener', 'action' => $action, 'mute_seconds' => $muteSeconds, 'reason' => 'url_shortener'];
            }
            if ($info['category'] === 'tg_invite' && !empty($linkCfg['block_tg_invites'])) {
                return ['triggered' => true, 'rule' => 'link_tg_invite', 'action' => $action, 'mute_seconds' => $muteSeconds, 'reason' => 'tg_invite_link'];
            }
            if ($info['category'] === 'tg_link' && (!empty($linkCfg['block_tg_channels']) || !empty($linkCfg['block_tg_groups']))) {
                return ['triggered' => true, 'rule' => 'link_tg', 'action' => $action, 'mute_seconds' => $muteSeconds, 'reason' => 'tg_link'];
            }
            if ($info['category'] === 'external' && !empty($linkCfg['block_external_urls'])) {
                return ['triggered' => true, 'rule' => 'link_external', 'action' => $action, 'mute_seconds' => $muteSeconds, 'reason' => 'external_link'];
            }
        }

        return null;
    }

    /** @param string[] $list */
    private function domainMatches(string $host, array $list): bool
    {
        foreach ($list as $entry) {
            $d = strtolower(trim($entry));
            if ($d === '') {
                continue;
            }
            if ($host === $d || str_ends_with($host, '.' . $d)) {
                return true;
            }
        }
        return false;
    }
}
