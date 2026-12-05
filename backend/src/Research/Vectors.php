<?php

declare(strict_types=1);

namespace App\Research;

/**
 * Embedding helpers. Chunk vectors are 384 little-endian float32 values
 * (1,536 bytes, spec 9.2), packed with pack('g*').
 */
final class Vectors
{
    public const DIMENSIONS = 384;

    /** @return list<float>|null null when the blob isn't a 384-float vector */
    public static function unpack(mixed $blob): ?array
    {
        if (!is_string($blob) || strlen($blob) !== self::DIMENSIONS * 4) {
            return null;
        }
        $values = unpack('g*', $blob);

        return $values === false ? null : array_values(array_map('floatval', $values));
    }

    /**
     * @param list<float> $a
     * @param list<float> $b
     */
    public static function cosine(array $a, array $b): float
    {
        $dot = 0.0;
        $na = 0.0;
        $nb = 0.0;
        foreach ($a as $i => $value) {
            $other = $b[$i] ?? 0.0;
            $dot += $value * $other;
            $na += $value * $value;
            $nb += $other * $other;
        }

        return $na > 0.0 && $nb > 0.0 ? $dot / (sqrt($na) * sqrt($nb)) : 0.0;
    }

    /**
     * @param list<list<float>> $vectors
     * @return list<float>|null
     */
    public static function mean(array $vectors): ?array
    {
        if ($vectors === []) {
            return null;
        }
        $sum = array_fill(0, self::DIMENSIONS, 0.0);
        foreach ($vectors as $vector) {
            foreach ($vector as $i => $value) {
                $sum[$i] += $value;
            }
        }
        $count = count($vectors);

        return array_map(static fn (float $value): float => $value / $count, $sum);
    }
}
