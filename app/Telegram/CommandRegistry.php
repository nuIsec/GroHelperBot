<?php

declare(strict_types=1);

namespace App\Telegram;

use App\Languages\Translator;

/**
 * Synchronized Telegram native command menu registry.
 * Registers localized public commands for all private chats and /admin ONLY for authorized admins.
 * Group chats have an empty command scope so unwanted menus never appear inside groups.
 */
final class CommandRegistry
{
    private BotApi $api;
    private Translator $translator;

    public function __construct(BotApi $api, Translator $translator)
    {
        $this->api = $api;
        $this->translator = $translator;
    }

    /**
     * @param int[] $authorizedAdminIds
     * @return array<string, bool>
     */
    public function syncAll(array $authorizedAdminIds = []): array
    {
        $results = [];
        $languages = ['ar', 'en', 'es', 'zh', 'ru'];

        // Default fallback (Arabic) for private chats — public commands only
        $defaultPublic = $this->publicCommands('ar');
        $res = $this->api->setMyCommands($defaultPublic, ['type' => 'all_private_chats']);
        $results['all_private_chats:default'] = (bool) $res['ok'];

        // Localized public commands for private chats
        foreach ($languages as $lang) {
            $res = $this->api->setMyCommands($this->publicCommands($lang), ['type' => 'all_private_chats'], $lang);
            $results["all_private_chats:{$lang}"] = (bool) $res['ok'];
        }

        // Explicitly clear group chat command menus so slash commands are suppressed
        $clearGroup = $this->api->deleteMyCommands(['type' => 'all_group_chats']);
        $results['clear_all_group_chats'] = (bool) $clearGroup['ok'];
        $clearGroupAdmins = $this->api->deleteMyCommands(['type' => 'all_chat_administrators']);
        $results['clear_all_chat_admins'] = (bool) $clearGroupAdmins['ok'];

        // Authorized global administrators receive /admin in their private chat scope only
        foreach (array_unique($authorizedAdminIds) as $adminId) {
            if ($adminId <= 0) {
                continue;
            }
            $res = $this->api->setMyCommands(
                $this->adminCommands('ar'),
                ['type' => 'chat', 'chat_id' => $adminId]
            );
            $results["admin_chat:{$adminId}:default"] = (bool) $res['ok'];
            foreach ($languages as $lang) {
                $res = $this->api->setMyCommands(
                    $this->adminCommands($lang),
                    ['type' => 'chat', 'chat_id' => $adminId],
                    $lang
                );
                $results["admin_chat:{$adminId}:{$lang}"] = (bool) $res['ok'];
            }
        }

        return $results;
    }

    /**
     * Sync commands for a single authorized admin chat (e.g. after switching language).
     */
    public function syncForUser(int $userId, string $lang, bool $isAdmin): void
    {
        $commands = $isAdmin ? $this->adminCommands($lang) : $this->publicCommands($lang);
        $this->api->setMyCommands($commands, ['type' => 'chat', 'chat_id' => $userId]);
    }

    /** @return array<int, array{command: string, description: string}> */
    public function publicCommands(string $lang): array
    {
        return [
            ['command' => 'start', 'description' => mb_substr($this->translator->get('cmd.start', [], $lang), 0, 250)],
        ];
    }

    /** @return array<int, array{command: string, description: string}> */
    public function adminCommands(string $lang): array
    {
        return [
            ['command' => 'start', 'description' => mb_substr($this->translator->get('cmd.start', [], $lang), 0, 250)],
            ['command' => 'admin', 'description' => mb_substr($this->translator->get('cmd.admin', [], $lang), 0, 250)],
        ];
    }
}
