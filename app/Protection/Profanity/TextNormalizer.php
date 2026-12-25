<?php

declare(strict_types=1);

namespace App\Protection\Profanity;

/**
 * Multilingual text normalization engine for Arabic, Latin, Spanish, Russian, and Chinese.
 * Inspired by separate candidate-path normalization patterns (token, separator-joined, repeat-collapsed, Arabizi).
 * Keeps optional ta-marbuta folding disabled by default to avoid false positives on Arabic nouns.
 */
final class TextNormalizer
{
    private const HOMOGLYPHS = [
        // Cyrillic lookalikes -> Latin
        'а' => 'a', 'е' => 'e', 'о' => 'o', 'р' => 'p', 'с' => 'c', 'у' => 'y', 'х' => 'x',
        'і' => 'i', 'ј' => 'j', 'к' => 'k', 'м' => 'm', 'т' => 't', 'в' => 'b', 'н' => 'h',
        // Greek lookalikes -> Latin
        'α' => 'a', 'β' => 'b', 'ε' => 'e', 'ο' => 'o', 'ρ' => 'p', 'κ' => 'k', 'τ' => 't',
        // Fullwidth & stylized symbols
        '＠' => 'a', '@' => 'a', '$' => 's', '!' => 'i', '€' => 'e',
    ];

    private const ARABIC_DIGITS = [
        '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
        '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
        '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
    ];

    /**
     * Primary normalization preserving word boundaries for low false-positive matching.
     */
    public static function normalize(string $text, bool $foldTaMarbuta = false): string
    {
        if ($text === '') {
            return '';
        }

        // NFKC compatibility decomposition/composition when ext-intl is installed
        if (class_exists(\Normalizer::class)) {
            $norm = \Normalizer::normalize($text, \Normalizer::FORM_KC);
            if (is_string($norm)) {
                $text = $norm;
            }
        }

        $text = mb_strtolower($text, 'UTF-8');

        // Remove zero-width, bidi overrides, soft hyphens, format controls, and Arabic tatweel/kashida
        $text = (string) preg_replace('/[\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2060}-\x{206F}\x{FEFF}\x{00AD}\x{0640}]/u', '', $text);

        // Strip Arabic diacritics / harakat & combining marks
        $text = (string) preg_replace('/[\x{0610}-\x{061A}\x{064B}-\x{065F}\x{0670}\x{06D6}-\x{06DC}\x{06DF}-\x{06E4}\x{06E7}\x{06E8}\x{06EA}-\x{06ED}]/u', '', $text);

        // Arabic alef & Persian keyboard variants
        $map = [
            'أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ٱ' => 'ا',
            'ؤ' => 'و', 'ئ' => 'ي', 'ى' => 'ي',
            'ی' => 'ي', 'ے' => 'ي', 'ک' => 'ك', 'گ' => 'ك',
            'ڤ' => 'ف', 'پ' => 'ب', 'چ' => 'ج',
        ];
        if ($foldTaMarbuta) {
            $map['ة'] = 'ه';
        }
        $text = strtr($text, $map);
        $text = strtr($text, self::ARABIC_DIGITS);
        $text = strtr($text, self::HOMOGLYPHS);

        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    /**
     * Build obfuscation-resistant detection candidates for strict profanity checks:
     * 1. standard: word-boundary preserving normalized form
     * 2. stripped: removes intra-word asterisks, dots, dashes, underscores, slashes (e.g. ك*سمك / k*smk)
     * 3. compact: joins single-letter separated runs (e.g. "ك س م ك" -> "كسمك")
     * 4. dedup: collapses 3+ repeated letters down to 1 (e.g. "كسممممك" -> "كسمك")
     * 5. arabizi: conservative leetspeak pass for Latin+digit slang (e.g. 7->h, 5->kh, 3->a, 0->o, 1->i, 4->a)
     *
     * @return array{standard: string, stripped: string, compact: string, dedup: string, arabizi: string}
     */
    public static function candidates(string $text, bool $foldTaMarbuta = false, bool $arabizi = true): array
    {
        $standard = self::normalize($text, $foldTaMarbuta);

        // Strip inserted punctuation/symbols between letters (preserves spaces)
        $stripped = (string) preg_replace('/[^\p{L}\p{N}\s]/u', '', $standard);
        $stripped = trim((string) preg_replace('/\s+/u', ' ', $stripped));

        // Join sequences of isolated single-letter tokens (e.g., "ك س م ك" -> "كسمك", "f u c k" -> "fuck")
        $compact = (string) preg_replace_callback(
            '/(?:(?<=^|\s)\p{L}(?:\s+\p{L}){2,}(?=\s|$))/u',
            static fn(array $m): string => (string) preg_replace('/\s+/u', '', $m[0]),
            $stripped
        );

        // Also build run-collapsed copy (2+ repeated chars -> 1 for matching obfuscated stretches)
        $dedup = (string) preg_replace('/(\p{L})\1{1,}/u', '$1', $compact);

        $arabiziText = '';
        if ($arabizi) {
            $arabiziText = strtr($dedup, [
                '0' => 'o',
                '1' => 'i',
                '3' => 'a',
                '4' => 'a',
                '5' => 'kh',
                '6' => 't',
                '7' => 'h',
                '8' => 'g',
                '9' => 'q',
            ]);
        }

        return [
            'standard' => $standard,
            'stripped' => $stripped,
            'compact' => $compact,
            'dedup' => $dedup,
            'arabizi' => $arabiziText,
        ];
    }
}
