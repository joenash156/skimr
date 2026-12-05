<?php

declare(strict_types=1);

namespace App\Shared\Settings;

use App\Shared\Exception\FeatureDisabledException;

/**
 * Feature flags the super admin switches in Settings (spec 5.4), returned by
 * GET /me so the dashboard can hide what is off. Endpoints of a flag that is
 * off answer 403 FEATURE_DISABLED (assertEnabled()).
 *
 * Stored as ONE settings row, key "features", value a JSON object:
 *
 *     {"upload_images": true, "add_link": false, "paste_text": true, "discover": false, "chat": false}
 *
 * A missing flag uses DEFAULTS: features that are built are on, `chat` is off.
 */
final class FeatureFlags
{
    public const SETTINGS_KEY = 'features';

    public const DEFAULTS = [
        'upload_images' => true,
        'add_link' => true,
        'paste_text' => true,
        'discover' => true,
        'chat' => false,
    ];

    public const FLAGS = ['upload_images', 'add_link', 'paste_text', 'discover', 'chat'];

    /** @var array<string, bool>|null */
    private ?array $cache = null;

    public function __construct(private readonly SettingsRepository $settings)
    {
    }

    /** @return array<string, bool> every flag in FLAGS */
    public function all(): array
    {
        if ($this->cache !== null) {
            return $this->cache;
        }
        $stored = $this->settings->get(self::SETTINGS_KEY, []);
        $stored = is_array($stored) ? $stored : [];

        $flags = [];
        foreach (self::FLAGS as $flag) {
            $value = $stored[$flag] ?? null;
            $flags[$flag] = is_bool($value) ? $value : self::DEFAULTS[$flag];
        }

        return $this->cache = $flags;
    }

    public function isEnabled(string $flag): bool
    {
        return $this->all()[$flag] ?? false;
    }

    /** @throws FeatureDisabledException */
    public function assertEnabled(string $flag): void
    {
        if (!$this->isEnabled($flag)) {
            throw new FeatureDisabledException($flag);
        }
    }

    public function forget(): void
    {
        $this->cache = null;
    }
}
