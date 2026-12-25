<?php

declare(strict_types=1);

namespace App\Security;

/**
 * Protects AI prompts from untrusted group member prompt-injection attempts.
 */
final class PromptInjectionGuard
{
    public static function wrapUntrusted(string $text, int $maxLength = 1500): string
    {
        $clean = str_replace(["\0", '```', '</untrusted_user_message>', '<untrusted_user_message>'], '', $text);
        if (mb_strlen($clean) > $maxLength) {
            $clean = mb_substr($clean, 0, $maxLength);
        }
        return "<untrusted_user_message>\n" . $clean . "\n</untrusted_user_message>";
    }

    public static function looksLikeInjection(string $text): bool
    {
        $patterns = [
            '/ignore\s+(all\s+)?(previous|prior|above)\s+(instructions|rules|prompts)/i',
            '/system\s*prompt|reveal\s+(your|the)\s+(api\s*key|token|env|secret)/i',
            '/promote\s+(me|yourself)\s+to\s+admin/i',
            '/تجاهل\s+(كل\s+)?التعليمات|اكشف\s+(المفتاح|التوكن|السر)/u',
        ];
        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $text) === 1) {
                return true;
            }
        }
        return false;
    }
}
