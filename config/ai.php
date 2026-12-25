<?php

declare(strict_types=1);

return [
    'default_provider' => (string) ($_ENV['AI_DEFAULT_PROVIDER'] ?? 'gemini'),
    'request_timeout' => max(5, min(60, (int) ($_ENV['AI_REQUEST_TIMEOUT'] ?? 20))),
    'confidence_threshold' => max(0.5, min(0.99, (float) ($_ENV['AI_CONFIDENCE_THRESHOLD'] ?? 0.78))),
    'rate_limit_per_minute' => max(1, (int) ($_ENV['AI_RATE_LIMIT_PER_MINUTE'] ?? 20)),
    'providers' => [
        'gemini' => [
            'enabled' => filter_var($_ENV['GEMINI_ENABLED'] ?? true, FILTER_VALIDATE_BOOL),
            'label' => 'Google Gemini',
            'api_base' => rtrim((string) ($_ENV['GEMINI_API_BASE'] ?? 'https://generativelanguage.googleapis.com/v1beta'), '/'),
            'default_model' => (string) ($_ENV['GEMINI_DEFAULT_MODEL'] ?? 'gemini-2.5-flash'),
            'suggested_models' => [
                'gemini-2.5-flash',
                'gemini-2.5-pro',
                'gemini-2.0-flash',
            ],
        ],
        'groq' => [
            'enabled' => filter_var($_ENV['GROQ_ENABLED'] ?? true, FILTER_VALIDATE_BOOL),
            'label' => 'Groq',
            'api_base' => rtrim((string) ($_ENV['GROQ_API_BASE'] ?? 'https://api.groq.com/openai/v1'), '/'),
            'default_model' => (string) ($_ENV['GROQ_DEFAULT_MODEL'] ?? 'llama-3.3-70b-versatile'),
            'suggested_models' => [
                'llama-3.3-70b-versatile',
                'llama-3.1-8b-instant',
                'qwen-qwq-32b',
            ],
        ],
        'openrouter' => [
            'enabled' => filter_var($_ENV['OPENROUTER_ENABLED'] ?? true, FILTER_VALIDATE_BOOL),
            'label' => 'OpenRouter',
            'api_base' => rtrim((string) ($_ENV['OPENROUTER_API_BASE'] ?? 'https://openrouter.ai/api/v1'), '/'),
            'default_model' => (string) ($_ENV['OPENROUTER_DEFAULT_MODEL'] ?? 'openai/gpt-4o-mini'),
            'app_title' => (string) ($_ENV['OPENROUTER_APP_TITLE'] ?? 'Al-Haris Telegram Bot'),
            'suggested_models' => [
                'openai/gpt-4o-mini',
                'google/gemini-2.5-flash',
                'anthropic/claude-3.5-haiku',
                'meta-llama/llama-3.3-70b-instruct',
            ],
        ],
    ],
];
