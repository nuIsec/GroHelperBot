<?php

declare(strict_types=1);

namespace App\Core;

use App\Admin\AdminPanel;
use App\Admin\GroupPanel;
use App\AI\AIManager;
use App\AI\ContextManager;
use App\AI\ModerationEngine;
use App\AI\ModeratorReplyHandler;
use App\AI\PermissionValidator;
use App\AI\PrivateAssistant;
use App\AI\Providers\GeminiProvider;
use App\AI\Providers\GroqProvider;
use App\AI\Providers\OpenRouterProvider;
use App\AI\SocialInteraction;
use App\AutoReply\AutoReplyService;
use App\Database\Database;
use App\Handlers\CallbackHandler;
use App\Handlers\GroupHandler;
use App\Handlers\MembershipHandler;
use App\Handlers\PrivateHandler;
use App\Languages\LanguageResolver;
use App\Languages\Translator;
use App\Logging\AuditLogger;
use App\Logging\StatsService;
use App\Middleware\GroupCommandSuppressionMiddleware;
use App\Middleware\MandatorySubMiddleware;
use App\Middleware\UpdateDedupMiddleware;
use App\Moderation\ModerationService;
use App\Protection\Advanced\AdvancedProtection;
use App\Protection\AntiFlood\AntiFloodProtection;
use App\Protection\AntiRaid\AntiRaidProtection;
use App\Protection\AntiSpam\AntiSpamProtection;
use App\Protection\Captcha\CaptchaService;
use App\Protection\LinkProtection\LinkProtection;
use App\Protection\MediaProtection\MediaProtection;
use App\Protection\Profanity\ProfanityProtection;
use App\Protection\ProtectionPipeline;
use App\Protection\ProtectionSettingsService;
use App\Security\Authorization;
use App\Security\CallbackGuard;
use App\Services\BotSettingsService;
use App\Services\BroadcastService;
use App\Services\ConversationStateService;
use App\Telegram\BotApi;
use App\Telegram\CommandRegistry;
use App\Telegram\UpdateContext;
use App\Welcome\WelcomeService;

final class Bootstrap
{
    public readonly string $basePath;
    /** @var array<string, mixed> */
    public readonly array $appConfig;
    /** @var array<string, mixed> */
    public readonly array $dbConfig;
    /** @var array<string, mixed> */
    public readonly array $aiConfig;
    /** @var array<string, mixed> */
    public readonly array $protConfig;

    public readonly Logger $logger;
    public readonly HttpClient $http;
    public readonly Database $db;
    public readonly RateLimiter $rateLimiter;
    public readonly BotApi $api;
    public readonly Translator $translator;
    public readonly LanguageResolver $langResolver;
    public readonly Authorization $auth;
    public readonly CallbackGuard $callbacks;
    public readonly CommandRegistry $commands;
    public readonly UpdateDedupMiddleware $dedup;
    public readonly MandatorySubMiddleware $msub;
    public readonly BotSettingsService $botSettings;
    public readonly ConversationStateService $states;
    public readonly AuditLogger $audit;
    public readonly StatsService $stats;
    public readonly ModerationService $moderation;
    public readonly ProtectionSettingsService $protSettings;
    public readonly CaptchaService $captcha;
    public readonly AntiFloodProtection $antiFlood;
    public readonly AntiRaidProtection $antiRaid;
    public readonly BroadcastService $broadcasts;
    public readonly AutoReplyService $autoReplies;
    public readonly WelcomeService $welcome;
    public readonly PrivateHandler $privateHandler;
    public readonly GroupHandler $groupHandler;
    public readonly MembershipHandler $membershipHandler;
    public readonly CallbackHandler $callbackHandler;

    public function __construct(string $basePath)
    {
        $this->basePath = rtrim($basePath, DIRECTORY_SEPARATOR);
        Env::load($this->basePath);

        $this->appConfig = require $this->basePath . '/config/app.php';
        $this->dbConfig = require $this->basePath . '/config/database.php';
        $this->aiConfig = require $this->basePath . '/config/ai.php';
        $this->protConfig = require $this->basePath . '/config/protections.php';

        date_default_timezone_set((string) ($this->appConfig['timezone'] ?? 'Africa/Cairo'));
        SecretMasker::register((string) ($this->appConfig['bot_token'] ?? ''));
        SecretMasker::register((string) ($this->appConfig['webhook_secret'] ?? ''));
        SecretMasker::register((string) ($this->appConfig['key'] ?? ''));

        $this->logger = new Logger($this->basePath . '/storage/logs', (string) ($this->appConfig['log_level'] ?? 'warning'));
        $this->http = new HttpClient($this->logger);
        $this->db = new Database($this->dbConfig);
        $this->rateLimiter = new RateLimiter($this->db);
        $this->api = new BotApi((string) ($this->appConfig['bot_token'] ?? ''), $this->http, $this->logger);
        $this->translator = new Translator($this->basePath . '/languages');
        $this->langResolver = new LanguageResolver($this->db, $this->translator);
        $this->auth = new Authorization($this->db, $this->api, (array) ($this->appConfig['super_admin_ids'] ?? []));
        $this->callbacks = new CallbackGuard($this->db);
        $this->commands = new CommandRegistry($this->api, $this->translator);
        $this->dedup = new UpdateDedupMiddleware($this->db);
        $this->msub = new MandatorySubMiddleware($this->db, $this->api, $this->auth, $this->translator);
        $this->botSettings = new BotSettingsService($this->db);
        $this->states = new ConversationStateService($this->db);
        $this->audit = new AuditLogger($this->db, $this->api);
        $this->stats = new StatsService($this->db);
        $this->moderation = new ModerationService($this->db, $this->api, $this->audit);
        $this->protSettings = new ProtectionSettingsService($this->db);
        $this->captcha = new CaptchaService($this->db, $this->api, $this->translator, $this->auth);
        $this->antiFlood = new AntiFloodProtection($this->db);
        $this->antiRaid = new AntiRaidProtection($this->db);
        $this->broadcasts = new BroadcastService($this->db, $this->api, (int) ($this->appConfig['broadcast_global_rate_per_sec'] ?? 24));
        $this->autoReplies = new AutoReplyService($this->db, $this->rateLimiter, $this->api);
        $this->welcome = new WelcomeService($this->db, $this->api, $this->translator, $this->langResolver);

        $profanity = new ProfanityProtection($this->db);
        $antiSpam = new AntiSpamProtection($this->db);
        $links = new LinkProtection($this->db, (array) ($this->protConfig['url_shorteners'] ?? []));
        $media = new MediaProtection($this->db);
        $advanced = new AdvancedProtection($this->db);

        $pipeline = new ProtectionPipeline(
            $this->db, $this->protSettings, $this->antiFlood, $antiSpam, $links, $media,
            $profanity, $advanced, $this->moderation, $this->api, $this->translator, $this->langResolver
        );

        // AI Providers
        $providers = [];
        $provCfg = (array) ($this->aiConfig['providers'] ?? []);
        if (!empty($provCfg['gemini']['enabled'])) {
            $providers['gemini'] = new GeminiProvider($this->http, (string) $provCfg['gemini']['api_base'], (string) $provCfg['gemini']['default_model']);
        }
        if (!empty($provCfg['groq']['enabled'])) {
            $providers['groq'] = new GroqProvider($this->http, (string) $provCfg['groq']['api_base'], (string) $provCfg['groq']['default_model']);
        }
        if (!empty($provCfg['openrouter']['enabled'])) {
            $providers['openrouter'] = new OpenRouterProvider(
                $this->http,
                (string) $provCfg['openrouter']['api_base'],
                (string) $provCfg['openrouter']['default_model'],
                (string) $provCfg['openrouter']['app_title'],
                (string) ($this->appConfig['url'] ?? 'https://example.com')
            );
        }

        $appKey = trim((string) ($this->appConfig['key'] ?? ''));
        if ($appKey === '' || strlen($appKey) < 16) {
            throw new \RuntimeException('APP_KEY must be configured in .env with at least 16 characters.');
        }
        $encryption = new Encryption($appKey);
        $aiManager = new AIManager($this->db, $encryption, $this->rateLimiter, $providers, (int) ($this->aiConfig['request_timeout'] ?? 20));
        $aiContext = new ContextManager($this->db);
        $permValidator = new PermissionValidator($this->db, $this->auth);
        $aiMod = new ModerationEngine($aiManager, $aiContext, $this->auth, $this->moderation, $this->api, $this->translator, $this->langResolver);
        $modReplies = new ModeratorReplyHandler($aiManager, $aiContext, $permValidator, $this->auth, $this->moderation, $this->api, $this->translator, $this->langResolver);
        $assistant = new PrivateAssistant($this->db, $aiManager, $this->protSettings, $this->auth, $this->callbacks, $this->api, $this->translator);
        $social = new SocialInteraction($aiManager, $aiContext, $this->rateLimiter, $this->api);

        $adminPanel = new AdminPanel($this->db, $this->api, $this->translator, $this->stats, $this->botSettings, $this->broadcasts, $this->autoReplies, $this->audit, $this->logger);
        $groupPanel = new GroupPanel($this->db, $this->protSettings, $aiContext, $aiManager, $this->stats, $this->autoReplies, $this->translator);

        $this->privateHandler = new PrivateHandler(
            $this->db, $this->api, $this->auth, $this->translator, $this->langResolver,
            $this->msub, $this->botSettings, $this->states, $adminPanel, $aiManager,
            $assistant, $this->broadcasts, $profanity, $this->autoReplies, $this->stats,
            $this->protSettings
        );
        $cmdSuppress = new GroupCommandSuppressionMiddleware($this->db, $this->api);
        $this->groupHandler = new GroupHandler(
            $this->db, $this->api, $cmdSuppress, $this->captcha, $modReplies,
            $pipeline, $aiMod, $this->autoReplies, $social, $this->auth, $this->langResolver
        );
        $this->membershipHandler = new MembershipHandler(
            $this->db, $this->api, $this->protSettings, $this->antiRaid, $this->captcha, $this->welcome, $this->langResolver, $this->translator
        );
        $this->callbackHandler = new CallbackHandler(
            $this->db, $this->api, $this->auth, $this->callbacks, $this->translator, $this->langResolver,
            $this->msub, $this->captcha, $this->protSettings, $this->botSettings, $this->states,
            $adminPanel, $groupPanel, $this->privateHandler, $assistant, $aiManager,
            $this->broadcasts, $this->autoReplies, $this->commands
        );
    }

    public function dispatchUpdate(UpdateContext $ctx): string
    {
        $chatId = $ctx->getChatId();
        if (!$this->dedup->acquire($ctx->updateId, $chatId, $ctx->type)) {
            return 'duplicate';
        }

        switch ($ctx->type) {
            case 'callback_query':
                $this->callbackHandler->handle($ctx);
                break;

            case 'chat_member':
                $this->membershipHandler->handleChatMember($ctx);
                break;

            case 'my_chat_member':
                $this->membershipHandler->handleMyChatMember($ctx);
                break;

            case 'chat_join_request':
                $this->membershipHandler->handleJoinRequest($ctx);
                break;

            case 'message':
            case 'edited_message':
                if ($ctx->isPrivate()) {
                    $this->privateHandler->handle($ctx);
                } elseif ($ctx->isGroup()) {
                    if ($ctx->message !== null && (!empty($ctx->message['new_chat_members']) || !empty($ctx->message['left_chat_member']))) {
                        $this->membershipHandler->handleServiceJoinLeave($ctx);
                    }
                    $this->groupHandler->handle($ctx);
                }
                break;
        }

        return 'ok';
    }
}
