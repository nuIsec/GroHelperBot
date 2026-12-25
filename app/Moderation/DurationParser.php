<?php

declare(strict_types=1);

namespace App\Moderation;

/**
 * Parses temporary moderation durations across Arabic, English, Spanish, Chinese, and Russian.
 * Returns duration in seconds or null when ambiguous/missing.
 */
final class DurationParser
{
    public static function parseSeconds(string $text): ?int
    {
        $t = mb_strtolower(trim($text));
        if ($t === '') {
            return null;
        }

        // Arabic word-number normalization for common phrases
        $wordMap = [
            'ساعة واحدة' => '1 hour', 'ساعة' => '1 hour', 'ساعه' => '1 hour',
            'ساعتين' => '2 hours', 'ساعتان' => '2 hours',
            'دقيقة واحدة' => '1 minute', 'دقيقة' => '1 minute', 'دقيقه' => '1 minute',
            'دقيقتين' => '2 minutes', 'دقيقتان' => '2 minutes',
            'يوم واحد' => '1 day', 'يوم' => '1 day', 'يومين' => '2 days', 'يومان' => '2 days',
            'نصف ساعة' => '30 minutes', 'نص ساعة' => '30 minutes', 'نص ساعه' => '30 minutes',
            'ربع ساعة' => '15 minutes', 'ربع ساعه' => '15 minutes',
            'one minute' => '1 minute', 'a minute' => '1 minute',
            'one hour' => '1 hour', 'an hour' => '1 hour',
            'two hours' => '2 hours', 'three hours' => '3 hours', 'six hours' => '6 hours',
            'twelve hours' => '12 hours', 'one day' => '1 day', 'a day' => '1 day',
            'una hora' => '1 hour', 'un minuto' => '1 minute', 'un día' => '1 day', 'un dia' => '1 day',
            '一小时' => '1 hour', '1小时' => '1 hour', '半小时' => '30 minutes',
            'один час' => '1 hour', 'час' => '1 hour', 'минуту' => '1 minute', 'день' => '1 day',
        ];

        // Numeric + unit matching first (most precise)
        $unitPatterns = [
            '/(\d+)\s*(?:min|mins|minute|minutes|m|دقيقة|دقائق|دقيقه|دقايق|minuto|minutos|分钟|分|мин|минут|минуты)\b/iu' => 60,
            '/(\d+)\s*(?:hr|hrs|hour|hours|h|ساعة|ساعات|ساعه|hora|horas|小时|час|часа|часов)\b/iu' => 3600,
            '/(\d+)\s*(?:day|days|d|يوم|ايام|أيام|día|días|dia|dias|天|день|дня|дней)\b/iu' => 86400,
            '/(\d+)\s*(?:week|weeks|w|اسبوع|أسبوع|اسابيع|أسابيع|semana|semanas|周|неделя|недели|недель)\b/iu' => 604800,
        ];

        // Convert Arabic-Indic / Persian digits to ASCII
        $tAscii = strtr($t, [
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
            '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
            '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
        ]);

        foreach ($unitPatterns as $regex => $multiplier) {
            if (preg_match($regex, $tAscii, $m)) {
                $val = (int) $m[1];
                if ($val > 0) {
                    return min(365 * 86400, $val * $multiplier);
                }
            }
        }

        // Exact phrase fallback
        foreach ($wordMap as $phrase => $replacement) {
            if (str_contains($tAscii, $phrase)) {
                foreach ($unitPatterns as $regex => $multiplier) {
                    if (preg_match($regex, $replacement, $m)) {
                        return (int) $m[1] * $multiplier;
                    }
                }
            }
        }

        return null;
    }

    public static function formatHuman(int $seconds, string $lang): string
    {
        if ($seconds < 60) {
            return match ($lang) {
                'ar' => "{$seconds} ثانية",
                'es' => "{$seconds} segundos",
                'zh' => "{$seconds} 秒",
                'ru' => "{$seconds} сек.",
                default => "{$seconds} seconds",
            };
        }
        if ($seconds < 3600) {
            $m = (int) round($seconds / 60);
            return match ($lang) {
                'ar' => $m === 1 ? 'دقيقة واحدة' : ($m === 2 ? 'دقيقتين' : "{$m} دقائق"),
                'es' => $m === 1 ? '1 minuto' : "{$m} minutos",
                'zh' => "{$m} 分钟",
                'ru' => "{$m} мин.",
                default => $m === 1 ? '1 minute' : "{$m} minutes",
            };
        }
        if ($seconds < 86400) {
            $h = (int) round($seconds / 3600);
            return match ($lang) {
                'ar' => $h === 1 ? 'ساعة واحدة' : ($h === 2 ? 'ساعتين' : "{$h} ساعات"),
                'es' => $h === 1 ? '1 hora' : "{$h} horas",
                'zh' => "{$h} 小时",
                'ru' => "{$h} ч.",
                default => $h === 1 ? '1 hour' : "{$h} hours",
            };
        }
        $d = (int) round($seconds / 86400);
        return match ($lang) {
            'ar' => $d === 1 ? 'يوم واحد' : ($d === 2 ? 'يومين' : "{$d} أيام"),
            'es' => $d === 1 ? '1 día' : "{$d} días",
            'zh' => "{$d} 天",
            'ru' => "{$d} дн.",
            default => $d === 1 ? '1 day' : "{$d} days",
        };
    }
}
