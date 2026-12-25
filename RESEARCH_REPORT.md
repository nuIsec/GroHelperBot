# Research Report — @GroupHelpBot & 40 GitHub Repositories

This report separates **verified official behavior** and **source-level observations** from **repository metadata/descriptions** and **design proposals**, as required before implementation.

## 1. @GroupHelpBot Baseline

- **Verified (grouphelp.top & privacy policy):** Add as administrator and configure via `/settings`; `/rules` displays rules; `/list`, `/inactives`, `/info` exist; join CAPTCHA with timeout punishment, spam deletion, rapid-message throttling, NSFW detection, banned-word punishment, unwanted links, repeat promotions, incursions, timed restrictions, welcome messages, custom commands, recurring messages, group log channels, and private settings changes.
- **Inferred / Proposed for Al-Haris:** Exact menu taxonomy, warn-count escalation defaults, 6 CAPTCHA modes, granular 11-type media matrix, multi-provider AI moderation, and 5-language full parity.

## 2. Primary Architecture Decision

No single existing PHP repository provides a complete, unencumbered, Telegram-only inline panel covering multi-provider encrypted AI keys, 10 independent protection categories, atomic CAPTCHA locking, mandatory subscription verification, and 5-language parity **without** a web dashboard. Therefore, Al-Haris implements a clean modular PHP 8.2+ architecture from scratch, incorporating proven reviewed patterns from:

1. **`ildrm/telegram-manage-group-bot`** (PHP, MIT) — Webhook + cron layout, modular group settings, audit/rate-limit tables.
2. **`php-telegram-bot/core`** (PHP, MIT) — Update/callback abstraction concepts; native thin client chosen to keep shared-hosting footprint minimal.
3. **`abdullajonov-lab/ngap`** (PHP, Nutgram ecosystem) — Telegram-native admin panel menu grouping and pagination UX patterns.
4. **`Blaspsoft/blasp`** (PHP, MIT) — Homoglyph and normalization wrapper architecture preserving clean matching boundaries.
5. **`Salem-qahtani/arabic-profanity`** (TypeScript, MIT) — Separate token-boundary and separator-joined candidate passes for Arabic/Latin obfuscation (with `ة→ه` fold made optional).
6. **`karam-fikre/iraqi-dialect-bad-words`** (TypeScript, MIT) — Staged Arabic/Persian digit folding, tatweel/harakat stripping, and conservative Arabizi pass.

> **Excluded as bases:** `morpheusadam/TeleGuard` (Laravel 8 web dashboard + Redis), `Sp3rick/GroupHelp` (discontinued Node/GPL-3.0), `Newwayhome/grouphelpbot-tg-telegram` (TS/Python/Postgres/React dashboard, no detected license). `edge-tec/Telegramautobot` was checked and not found as an active public repository.

## 3. Survey of 40 Relevant GitHub Repositories

| # | Repository | Stack / License | Category | Concept Evaluated / Adapted | Evidence Level |
|---|---|---|---|---|---|
| 1 | [ildrm/telegram-manage-group-bot](https://github.com/ildrm/telegram-manage-group-bot) | PHP · MIT | Group Admin | Modular inline settings & cron worker layout | Verified README/layout |
| 2 | [php-telegram-bot/core](https://github.com/php-telegram-bot/core) | PHP · MIT | Bot SDK | Update dedup, persistence & allowed_updates | Verified SQL/structure |
| 3 | [abdullajonov-lab/ngap](https://github.com/abdullajonov-lab/ngap) | PHP · Nutgram | Admin Panel | Admin panel UX hierarchy & broadcast flows | Verified repo metadata |
| 4 | [morpheusadam/TeleGuard](https://github.com/morpheusadam/TeleGuard) | PHP/Laravel · MIT | Web Dashboard | Excluded (web dashboard; Redis overhead) | Verified README/layout |
| 5 | [Sp3rick/GroupHelp](https://github.com/Sp3rick/GroupHelp) | JS/Node · GPL-3.0 | Group Help | Discontinued; localization & plugin ideas | Verified README |
| 6 | [Newwayhome/grouphelpbot-tg-telegram](https://github.com/Newwayhome/grouphelpbot-tg-telegram) | TS/Py · None | AI + Group | Architecture reference only (no license) | Verified tree/migrations |
| 7 | [backmeupplz/shieldy](https://github.com/backmeupplz/shieldy) | TS · MIT | CAPTCHA | Separate admin mode picker vs newcomer flow | Source-inspected |
| 8 | [J-Rios/TLG_JoinCaptchaBot](https://github.com/J-Rios/TLG_JoinCaptchaBot) | Python · GPL-3.0 | CAPTCHA | Snapshot challenge mode per pending join | Source-inspected |
| 9 | [mxssl/tg-captcha-bot](https://github.com/mxssl/tg-captcha-bot) | Go · MIT | CAPTCHA | Minimal single-purpose join gate | Description metadata |
| 10 | [assimon/captcha-bot](https://github.com/assimon/captcha-bot) | Go · MIT | CAPTCHA | Timed challenge expiry cleanup | Description metadata |
| 11 | [fossifer/Telegram-CAPTCHA-bot](https://github.com/fossifer/Telegram-CAPTCHA-bot) | Python · MIT | CAPTCHA | Button/text verification UX | Description metadata |
| 12 | [AbirHasan2005/Emoji-Captcha-Bot](https://github.com/AbirHasan2005/Emoji-Captcha-Bot) | Python · Undetected | CAPTCHA | Emoji multiple-choice concept | Description metadata |
| 13 | [TelechaBot/Kitan](https://github.com/TelechaBot/Kitan) | TS · Apache-2.0 | CAPTCHA | Alternative join auth flow | Description metadata |
| 14 | [timoncool/tg-challenge-bot](https://github.com/timoncool/tg-challenge-bot) | TS · MIT | CAPTCHA | Dynamic quiz challenge UX | Description metadata |
| 15 | [umputun/tg-spam](https://github.com/umputun/tg-spam) | Go · MIT | Anti-Spam | Decoupling Telegram adapter from scorer | Description metadata |
| 16 | [OriginProtocol/telegram-moderator](https://github.com/OriginProtocol/telegram-moderator) | Python · MIT | Moderation | Moderation audit logging patterns | Description metadata |
| 17 | [backmeupplz/banofbot](https://github.com/backmeupplz/banofbot) | JS · MIT | Moderation | Threshold-based action initiation | Description metadata |
| 18 | [MasterGroosha/telegram-report-bot](https://github.com/MasterGroosha/telegram-report-bot) | Python · MIT | Reports | Moderator intake & escalation flow | Description metadata |
| 19 | [Gojo-Bots/Gojo_Satoru](https://github.com/Gojo-Bots/Gojo_Satoru) | Python · AGPL-3.0 | Group Mgmt | Rose-style locks & warns UX ideas | Description metadata |
| 20 | [LearningBotsOfficial/NomadeHelpBot](https://github.com/LearningBotsOfficial/NomadeHelpBot) | Python · Unclassified | Group Mgmt | Adaptive locks & inline admin UI | Description metadata |
| 21 | [RakinSV/Telegram-admin-app-project](https://github.com/RakinSV/Telegram-admin-app-project) | Python · Undetected | Roles/Anti-Raid | Guard role separation & anti-raid boundary | Description metadata |
| 22 | [altmemy/admin-bot](https://github.com/altmemy/admin-bot) | Python · Undetected | AI/Replies | Scheduled announcements & optional AI replies | Description metadata |
| 23 | [Priler/samurai](https://github.com/Priler/samurai) | Python · Undetected | AI Mod | Combining logs, word filters, and AI scoring | Description metadata |
| 24 | [anvarnarz/killspam-bot](https://github.com/anvarnarz/killspam-bot) | Python · PolyForm NC | AI Mod | Local pre-filter + LLM escalation | Description metadata |
| 25 | [matttsys/RayZen-Pilot](https://github.com/matttsys/RayZen-Pilot) | Python · AGPL-3.0 | AI/RTL UX | RTL-first admin UX & confirmation-gated AI | Description metadata |
| 26 | [uxbertlabs/arabic_bad_dirty_word_filter_list](https://github.com/uxbertlabs/arabic_bad_dirty_word_filter_list) | Data · MIT | Profanity | Seed Arabic vocabulary (review precision first) | Description metadata |
| 27 | [AhmedRedaAmin/ArabicSlangProfanity](https://github.com/AhmedRedaAmin/ArabicSlangProfanity) | Data · MIT | Profanity | Colloquial Arabic candidates | Description metadata |
| 28 | [karam-fikre/iraqi-dialect-bad-words](https://github.com/karam-fikre/iraqi-dialect-bad-words) | TS · MIT | Normalization | Staged Arabic/Arabizi normalization pipeline | Source-inspected |
| 29 | [Salem-qahtani/arabic-profanity](https://github.com/Salem-qahtani/arabic-profanity) | TS · MIT | Normalization | Separate token vs separator-joined matching | Source-inspected |
| 30 | [rafi138/profanityguard](https://github.com/rafi138/profanityguard) | Python · MIT | Profanity | Allowlisting & Arabic normalization | Description metadata |
| 31 | [ildrm/wordpress-control-contents](https://github.com/ildrm/wordpress-control-contents) | PHP · GPL-2.0 | Moderation | Policy versioning & shadow-mode ideas | Description metadata |
| 32 | [Blaspsoft/blasp](https://github.com/Blaspsoft/blasp) | PHP · MIT | Normalization | Homoglyph normalizer wrapper pattern | Source-inspected |
| 33 | [jo3-l/obscenity](https://github.com/jo3-l/obscenity) | TS · MIT | Profanity | Extensible obfuscation matcher concepts | Description metadata |
| 34 | [2Toad/Profanity](https://github.com/2Toad/Profanity) | TS · MIT | Profanity | Multilingual dictionary separation | Description metadata |
| 35 | [viperadnan-git/force-subscribe-telegram-bot](https://github.com/viperadnan-git/force-subscribe-telegram-bot) | Python · GPL-3.0 | Mandatory Sub | Gating access on channel membership | Description metadata |
| 36 | [xditya/ForceSub](https://github.com/xditya/ForceSub) | Python · GPL-3.0 | Mandatory Sub | Dedicated verify-button retry flow | Description metadata |
| 37 | [Codeflix-Bots/FileStore](https://github.com/Codeflix-Bots/FileStore) | Python · GPL-3.0 | Mandatory Sub | Multi-channel gate ordering | Description metadata |
| 38 | [TechifyBots/Contact-Bot](https://github.com/TechifyBots/Contact-Bot) | Python · MIT | Broadcast/Sub | Combined channel gate & broadcast UX | Description metadata |
| 39 | [m4mallu/broadcast-bot](https://github.com/m4mallu/broadcast-bot) | Python · GPL-3.0 | Broadcast | Text & media subscriber broadcast queue | Description metadata |
| 40 | [wangrongding/wechat-bot](https://github.com/wangrongding/wechat-bot) | JS · MIT | AI Chat | Provider-agnostic AI adapter pattern | Description metadata |

## 4. Key Architectural Safeguards Derived

- **Atomic CAPTCHA lock:** Generated column `active_lock` + `UNIQUE KEY (chat_id, user_id, active_lock)` prevents duplicate concurrent challenges at the MySQL layer.
- **No stale protection cache:** Every module reads fresh DB enabled flags inside `ProtectionPipeline::run()` before punishing.
- **Independent message IDs:** `ModeratorReplyHandler` tracks target `original_message_id` and moderator `command_message_id` separately, calculating expiration from `issued_at`.
- **Verified AI config updates:** `PrivateAssistant` writes through `ProtectionSettingsService` and reads the saved value back from MySQL before confirming success.
- **Zero-leak credentials:** `Encryption` uses AES-256-GCM; `SecretMasker` redacts bot tokens and API keys in logs; plaintext key messages are deleted immediately.
