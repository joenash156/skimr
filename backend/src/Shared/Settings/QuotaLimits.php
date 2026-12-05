<?php

declare(strict_types=1);

namespace App\Shared\Settings;

/**
 * The spec 6.6 limits, which the super admin can change in Settings (F12).
 * Stored as one settings row, key "quotas"; a missing value uses DEFAULTS.
 */
final class QuotaLimits
{
    public const SETTINGS_KEY = 'quotas';

    public const DEFAULTS = [
        'ai_requests_per_day' => 40,
        'links_per_day' => 30,
        'ocr_pages_per_day' => 10,
        'sources_per_project' => 30,
        'sources_per_user' => 100,
        'storage_mb' => 200,
    ];

    /** Inclusive bounds the API accepts for each limit. */
    public const BOUNDS = [
        'ai_requests_per_day' => [1, 10000],
        'links_per_day' => [1, 10000],
        'ocr_pages_per_day' => [0, 10000],
        'sources_per_project' => [1, 1000],
        'sources_per_user' => [1, 10000],
        'storage_mb' => [1, 100000],
    ];

    /** @var array<string, int>|null read once per request */
    private ?array $cache = null;

    public function __construct(private readonly SettingsRepository $settings)
    {
    }

    /** @return array<string, int> every key in DEFAULTS */
    public function all(): array
    {
        if ($this->cache !== null) {
            return $this->cache;
        }
        $stored = $this->settings->get(self::SETTINGS_KEY, []);
        $stored = is_array($stored) ? $stored : [];
        $limits = [];
        foreach (self::DEFAULTS as $key => $default) {
            $value = $stored[$key] ?? null;
            [$min, $max] = self::BOUNDS[$key];
            $limits[$key] = is_int($value) && $value >= $min && $value <= $max ? $value : $default;
        }

        return $this->cache = $limits;
    }

    public function get(string $key): int
    {
        return $this->all()[$key] ?? throw new \InvalidArgumentException('Unknown quota: ' . $key);
    }

    public function storageBytes(): int
    {
        return $this->get('storage_mb') * 1048576;
    }

    /** After Settings saves new values. */
    public function forget(): void
    {
        $this->cache = null;
    }
}
