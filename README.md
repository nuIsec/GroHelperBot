# Al-Haris — Advanced Telegram Group Management & AI Protection Bot (PHP 8.2+)

Production-ready, **Telegram-only** group management, modular protection, and multi-provider AI moderation platform written in **PHP 8.2+** with **MySQL / MariaDB**, Telegram Webhooks, and **zero web dashboard**.

## Key Features

- **100% Telegram-Only Administration**: Every control, group setting, mandatory subscription source, broadcast, welcome image, and AI credential is managed through private Telegram inline keyboards.
- **No Unwanted Commands in Groups**: `/start`, `/admin`, and unknown slash commands are silently suppressed inside groups and deleted when permitted.
- **Persistent 5-Language Interface**: **Arabic (default, RTL-friendly)**, English, Spanish, Chinese (Simplified), and Russian — 100% translated with strict per-user, per-group, and per-AI-response persistence.
- **Private `/start` Welcome Image**: Admin-uploadable welcome image rendered above buttons **only** on private `/start`. Admin Panel & Bot Settings buttons are strictly hidden from ordinary users and protected server-side.
- **10 Independent Protection Modules**: CAPTCHA (6 modes with **database-enforced single active challenge lock**), Anti-Spam, Anti-Flood (album grouping), Anti-Raid (rolling baseline), Link Protection (6 types + allow/blocklists), Media Protection (11 independent media types), Profanity Filter (Arabic/Latin/Cyrillic/Arabizi obfuscation normalization), Account Guard, New-Member Restrictions, and Advanced Rules.
- **Multi-Provider AI Integration**: Supports **Google Gemini**, **Groq**, and **OpenRouter** with user-owned **AES-256-GCM encrypted** multi-key pools, health testing, fallback routing, per-group modes (`autonomous`, `admin_only`, `selected_mods`, `hybrid`), natural-language reply-based moderation (tracking target and command message IDs separately), private AI configuration assistant (verified DB writes), and cooldown-protected social greetings.
- **Comprehensive Admin Panel (~30 features)**: Global statistics, user lookup/ban/unban, mandatory subscription (verifies real Telegram admin status + handles usernames, public links, private invite guidance, forwards, numeric IDs, and websites), rate-paced broadcast queue with progress tracking and cancellation, maintenance mode, delegated admins, welcome screen manager, global auto-replies, dynamic development channel button, and masked activity/error logs.

---

## System Requirements

- **PHP 8.2+** with extensions: `curl`, `json`, `mbstring`, `openssl`, `pdo`, `pdo_mysql` (`intl` strongly recommended for Unicode NFKC normalization).
- **MySQL 8.0+** or **MariaDB 10.4+** (required for generated column `active_lock` unique CAPTCHA constraint).
- **HTTPS** domain with valid TLS certificate for Telegram Webhooks.
- **Composer** (optional fallback PSR-4 autoloader is included if `vendor/` is absent).

---

## Installation & Startup

### 1. Upload & Install Dependencies

```bash
cd /path/to/telegram-group-bot
composer install --no-dev --optimize-autoloader
```

### 2. Configure Environment

```bash
cp .env.example .env
```

Edit `.env` with your real values:

- `BOT_TOKEN` — Token from `@BotFather`
- `BOT_USERNAME` — Bot username without `@`
- `SUPER_ADMIN_IDS` — Comma-separated numeric Telegram user IDs of global super admins
- `WEBHOOK_URL` — Full HTTPS URL to `webhook.php` (e.g., `https://bot.example.com/webhook.php`)
- `WEBHOOK_SECRET` — Random 32+ character string using `[A-Za-z0-9_-]`
- `APP_KEY` — Strong random key (16+ chars or `base64:...`) used to encrypt user-owned AI API keys
- `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD`
- Always wrap any `.env` value containing spaces in double quotes (e.g., `OPENROUTER_APP_TITLE="Al-Haris Telegram Bot"`).

Ensure `storage/logs/` and `storage/cache/` are writable by the PHP process (`chmod 750 storage/logs storage/cache`).

### 3. Run Database Migrations

```bash
php migrate.php
```

Safe to execute multiple times: applies only pending migrations, tracks applied versions in `migrations`, and preserves all existing production data.

### 4. Register Webhook & Localized Bot Commands

```bash
php webhook.php
```

Running from CLI automatically:
1. Validates `.env` configuration.
2. Calls `setWebhook` with `secret_token` and all required `allowed_updates` (`message`, `edited_message`, `callback_query`, `chat_member`, `my_chat_member`, `chat_join_request`).
3. Registers localized private command menus via `setMyCommands` (`/start` for all private chats; `/admin` **only** for authorized admin chat scopes; group menus cleared).
4. Verifies active state via `getWebhookInfo`. Never prints `BOT_TOKEN` or `WEBHOOK_SECRET`.

### 5. Configure Background Worker (Cron)

Add to crontab so temporary mute/ban expirations, expired CAPTCHAs, broadcast batches, welcome auto-deletions, and log cleanup run reliably every minute:

```cron
* * * * * php /path/to/telegram-group-bot/worker.php >> /dev/null 2>&1
```

---

## BotFather & Group Permissions

1. In `@BotFather`, disable **Group Privacy Mode** (`/setprivacy` -> Disable) so the bot can inspect group messages for protection rules, AI moderation, and auto-replies.
2. Add the bot as an **Administrator** in each group with:
   - Delete Messages
   - Restrict Members
   - Invite Users (if handling `chat_join_request`)
3. For **Mandatory Subscription**, promote the bot to **Administrator** in each required channel or group before adding it inside `Admin Panel → Mandatory Sub`.

---

## Running Unit Tests

```bash
php tests/run.php
```

Tests verify Arabic/Latin obfuscation normalization, multilingual duration parsing, UTF-16 entity extraction, `ChatResolver` inputs, strict AI JSON validation, secret redaction, inline keyboard 64-byte limits, and 100% translation key parity across all 5 languages.

---

## Security Notes

- `.htaccess` denies public HTTP access to `.env`, `app/`, `config/`, `database/`, `languages/`, `storage/`, `vendor/`, `migrate.php`, and `worker.php`.
- `webhook.php` rejects unauthenticated HTTP requests using `hash_equals` on `X-Telegram-Bot-Api-Secret-Token` and never exposes webhook registration via HTTP.
- All SQL queries use PDO prepared statements (`ATTR_EMULATE_PREPARES => false`).
- All user-owned AI API keys are encrypted with AES-256-GCM at rest, strictly isolated per `owner_user_id`, deleted from private chat history immediately upon entry, and masked from logs by `SecretMasker`.
- Every AI moderation action passes through deterministic `ActionParser` + `PermissionValidator` checks in PHP.
- Unverified members are blocked across all private commands and callbacks by `MandatorySubMiddleware`.

## License

MIT License — see `LICENSE`.
