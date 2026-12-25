<?php

declare(strict_types=1);

/**
 * Cron-compatible background worker (recommended every minute via crontab):
 *   * * * * * php /path/to/telegram-group-bot/worker.php >> /dev/null 2>&1
 *
 * Handles:
 *   - Restoring expired temporary mutes & bans
 *   - Enforcing expired CAPTCHA challenges
 *   - Processing rate-paced broadcast batches
 *   - Executing scheduled welcome auto-deletions
 *   - Pruning expired sessions, tokens, flood/raid windows, and old logs
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

$basePath = __DIR__;
$autoload = $basePath . '/vendor/autoload.php';
if (is_file($autoload)) {
    require $autoload;
} else {
    spl_autoload_register(static function (string $class) use ($basePath): void {
        if (str_starts_with($class, 'App\\')) {
            $path = $basePath . '/app/' . str_replace('\\', '/', substr($class, 4)) . '.php';
            if (is_file($path)) {
                require $path;
            }
        }
    });
}

use App\Core\Bootstrap;

$lockFile = $basePath . '/storage/cache/worker.lock';
$lockFp = @fopen($lockFile, 'c+');
if ($lockFp === false || !flock($lockFp, LOCK_EX | LOCK_NB)) {
    exit(0);
}

try {
    $app = new Bootstrap($basePath);
    $batch = (int) ($app->appConfig['worker_batch_size'] ?? 25);

    $exp = $app->moderation->processExpirations($batch);
    $cap = $app->captcha->processExpired($batch);
    $bc = $app->broadcasts->processBatch($batch);

    // Execute due scheduled message deletions (welcome/goodbye cleanup)
    $tasks = $app->db->fetchAll("
        SELECT * FROM `scheduled_tasks`
        WHERE `status` = 'pending' AND `run_at` <= UTC_TIMESTAMP()
        ORDER BY `run_at` ASC LIMIT ?
    ", [$batch]);
    foreach ($tasks as $t) {
        $payload = json_decode((string) ($t['payload_json'] ?? '{}'), true);
        if ($t['task_type'] === 'delete_message' && !empty($t['chat_id']) && !empty($payload['message_id'])) {
            $app->api->deleteMessage((int) $t['chat_id'], (int) $payload['message_id']);
        }
        $app->db->execute("UPDATE `scheduled_tasks` SET `status` = 'done' WHERE `id` = ?", [$t['id']]);
    }

    // Lightweight housekeeping
    $app->rateLimiter->cleanupExpired();
    $app->callbacks->cleanupExpired();
    $app->states->cleanupExpired();
    $app->antiFlood->cleanupOld();
    $app->antiRaid->cleanupOld();
    $app->dedup->cleanupOlderThanDays((int) ($app->appConfig['webhook_retention_days'] ?? 7));

    echo sprintf(
        "[OK] unmuted=%d unbanned=%d captcha_expired=%d broadcast_sent=%d tasks=%d\n",
        $exp['unmuted'], $exp['unbanned'], $cap, $bc, count($tasks)
    );
} catch (\Throwable $e) {
    fwrite(STDERR, "[WORKER ERROR] " . $e->getMessage() . PHP_EOL);
    exit(1);
} finally {
    flock($lockFp, LOCK_UN);
    fclose($lockFp);
}
