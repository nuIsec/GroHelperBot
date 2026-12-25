<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Database\Database;
use App\Telegram\BotApi;
use App\Telegram\UpdateContext;

/**
 * Mandatory rule: No /start or unwanted bot commands inside groups.
 * Silently suppresses slash commands and deletes recognized command messages when enabled & permitted.
 */
final class GroupCommandSuppressionMiddleware
{
    private Database $db;
    private BotApi $api;

    public function __construct(Database $db, BotApi $api)
    {
        $this->db = $db;
        $this->api = $api;
    }

    /**
     * @return bool True if the update was a command and has been suppressed (stop further processing).
     */
    public function handle(UpdateContext $ctx): bool
    {
        if (!$ctx->isGroup() || !$ctx->isCommand()) {
            return false;
        }

        $chatId = $ctx->getChatId();
        $messageId = $ctx->getMessageId();
        $command = $ctx->getCommandName();

        if ($chatId !== null && $messageId !== null && in_array($command, ['/start', '/admin', '/help', '/settings', '/panel'], true)) {
            $deleteEnabled = $this->db->scalar(
                "SELECT `delete_group_commands` FROM `group_settings` WHERE `chat_id` = ?",
                [$chatId]
            );
            // Default to deleting recognized bot commands in groups if row doesn't exist yet
            if ($deleteEnabled === false || (int) $deleteEnabled === 1) {
                $this->api->deleteMessage($chatId, $messageId);
            }
        }

        // Always suppress any response to slash commands in groups
        return true;
    }
}
