<?php

declare(strict_types=1);

/**
 * Dual-purpose entrypoint safely separating CLI setup from HTTP Telegram webhook delivery:
 *   - CLI (`php webhook.php`): validates .env, registers webhook via setWebhook,
 *     syncs localized commands via setMyCommands, and verifies via getWebhookInfo.
 *     NEVER prints BOT_TOKEN or WEBHOOK_SECRET.
 *   - HTTP POST: verifies X-Telegram-Bot-Api-Secret-Token header, parses update,
 *     deduplicates update_id, dispatches handlers, and returns fast 200 OK.
 */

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
use App\Core\Env;
use App\Core\SecretMasker;
use App\Telegram\UpdateContext;

Env::load($basePath);

// =============================================================================
// 1. CLI MODE: Automatic Webhook & Command Menu Registration
// =============================================================================
if (PHP_SAPI === 'cli') {
    $missing = Env::validateRequired(['BOT_TOKEN', 'WEBHOOK_URL', 'WEBHOOK_SECRET', 'APP_KEY']);
    if ($missing !== []) {
        fwrite(STDERR, "[ERROR] Missing required .env keys: " . implode(', ', $missing) . PHP_EOL);
        exit(1);
    }

    $webhookUrl = (string) Env::get('WEBHOOK_URL');
    $webhookSecret = (string) Env::get('WEBHOOK_SECRET');
    if (!str_starts_with(strtolower($webhookUrl), 'https://')) {
        fwrite(STDERR, "[ERROR] WEBHOOK_URL must use HTTPS.\n");
        exit(1);
    }
    if (strlen($webhookSecret) < 16 || !preg_match('/^[A-Za-z0-9_-]+$/', $webhookSecret)) {
        fwrite(STDERR, "[ERROR] WEBHOOK_SECRET must be 16+ chars using [A-Za-z0-9_-] only.\n");
        exit(1);
    }

    try {
        $app = new Bootstrap($basePath);
        echo "Checking current Telegram webhook info...\n";
        $infoBefore = $app->api->getWebhookInfo();
        $currentUrl = ($infoBefore['ok'] && is_array($infoBefore['result'])) ? (string) ($infoBefore['result']['url'] ?? '') : '';

        if ($currentUrl === $webhookUrl) {
            echo "[INFO] Webhook URL is already set. Refreshing secret & allowed_updates...\n";
        }

        $setRes = $app->api->setWebhook(
            $webhookUrl,
            $webhookSecret,
            (array) ($app->appConfig['allowed_updates'] ?? []),
            (int) ($app->appConfig['webhook_max_connections'] ?? 40),
            (bool) ($app->appConfig['webhook_drop_pending'] ?? false)
        );
        if (!$setRes['ok']) {
            fwrite(STDERR, "[ERROR] setWebhook failed: " . SecretMasker::mask((string) ($setRes['description'] ?? 'Unknown')) . PHP_EOL);
            exit(1);
        }

        // Sync localized private commands (/start public, /admin ONLY for authorized admins)
        $adminIds = (array) ($app->appConfig['super_admin_ids'] ?? []);
        try {
            $dbAdmins = $app->db->fetchAll("SELECT `user_id` FROM `bot_admins`");
            foreach ($dbAdmins as $row) {
                $adminIds[] = (int) $row['user_id'];
            }
        } catch (\Throwable) {
            echo "[WARN] Could not query bot_admins table (run php migrate.php first).\n";
        }

        $cmdResults = $app->commands->syncAll(array_values(array_unique(array_map('intval', $adminIds))));
        $cmdOk = count(array_filter($cmdResults));
        $cmdTotal = count($cmdResults);
        echo "[OK] Registered localized command scopes ({$cmdOk}/{$cmdTotal} succeeded).\n";

        // Verify active webhook state via getWebhookInfo
        $verify = $app->api->getWebhookInfo();
        if (!$verify['ok'] || !is_array($verify['result'])) {
            fwrite(STDERR, "[ERROR] Failed to verify webhook via getWebhookInfo.\n");
            exit(1);
        }

        $info = $verify['result'];
        echo "\n--- Webhook Status ---\n";
        echo "Active URL      : " . ($info['url'] ?? '') . "\n";
        echo "Pending updates : " . (int) ($info['pending_update_count'] ?? 0) . "\n";
        echo "Max connections : " . (int) ($info['max_connections'] ?? 0) . "\n";
        echo "Last error      : " . (!empty($info['last_error_message']) ? SecretMasker::mask((string) $info['last_error_message']) : 'None') . "\n";
        echo "Status          : ACTIVE\n";
        exit(0);
    } catch (\Throwable $e) {
        fwrite(STDERR, "[ERROR] " . SecretMasker::mask($e->getMessage()) . PHP_EOL);
        exit(1);
    }
}

// =============================================================================
// 2. HTTP MODE: Telegram Update Receiver (NO unauthenticated registration allowed)
// =============================================================================
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    header('Content-Type: application/json');
    echo json_encode(['ok' => false, 'error' => 'Method Not Allowed']);
    exit;
}

$expectedSecret = (string) Env::get('WEBHOOK_SECRET', '');
$receivedSecret = (string) ($_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN'] ?? '');
if ($expectedSecret === '' || $receivedSecret === '' || !hash_equals($expectedSecret, $receivedSecret)) {
    http_response_code(403);
    header('Content-Type: application/json');
    echo json_encode(['ok' => false, 'error' => 'Unauthorized']);
    exit;
}

$rawBody = file_get_contents('php://input') ?: '';
$payload = json_decode($rawBody, true);
if (!is_array($payload) || !isset($payload['update_id'])) {
    http_response_code(400);
    header('Content-Type: application/json');
    echo json_encode(['ok' => false, 'error' => 'Invalid update payload']);
    exit;
}

$start = microtime(true);
$status = 'ok';
$errSummary = null;
$app = null;
$ctx = new UpdateContext($payload);

try {
    $app = new Bootstrap($basePath);
    $status = $app->dispatchUpdate($ctx);
} catch (\Throwable $e) {
    $status = 'error';
    $errSummary = mb_substr(SecretMasker::mask($e->getMessage()), 0, 250);
    if ($app !== null) {
        $app->logger->error('Webhook dispatch error', ['update_id' => $ctx->updateId, 'error' => $errSummary]);
    }
}

$latencyMs = (int) round((microtime(true) - $start) * 1000);
if ($app !== null) {
    try {
        $app->db->execute(
            "INSERT INTO `webhook_logs` (`update_id`, `update_type`, `status`, `latency_ms`, `error_summary`) VALUES (?, ?, ?, ?, ?)",
            [$ctx->updateId, $ctx->type, $status === 'duplicate' ? 'duplicate' : ($status === 'error' ? 'error' : 'ok'), $latencyMs, $errSummary]
        );
    } catch (\Throwable) {
    }
}

http_response_code(200);
header('Content-Type: application/json');
echo json_encode(['ok' => true]);
