<?php

declare(strict_types=1);

namespace App\Public\Synthesis;

/**
 * Public synthesis pages show short quotes only (spec 6.7): at most 2 sentences,
 * and never a long passage even when it has no full stop.
 */
final class ShortQuote
{
    public const MAX_SENTENCES = 2;
    public const MAX_LENGTH = 400;

    public static function of(string $quote): string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', $quote));
        // A sentence ends at . ! ? (or …) before a space and a capital, a digit or an opening quote.
        $sentences = preg_split('/(?<=[.!?…])\s+(?=[\p{Lu}\p{N}"“‘(\[])/u', $text) ?: [$text];
        $short = implode(' ', array_slice($sentences, 0, self::MAX_SENTENCES));
        $cut = count($sentences) > self::MAX_SENTENCES;
        if (mb_strlen($short) > self::MAX_LENGTH) {
            $short = mb_substr($short, 0, self::MAX_LENGTH);
            $space = mb_strrpos($short, ' ');
            $short = (string) preg_replace('/[\s,;:–—-]+$/u', '', $space === false ? $short : mb_substr($short, 0, $space));
            $cut = true;
        }

        return $cut ? $short . ' …' : $short;
    }
}
