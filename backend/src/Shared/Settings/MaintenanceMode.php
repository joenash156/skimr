<?php

declare(strict_types=1);

namespace App\Shared\Settings;

/**
 * Maintenance mode (spec 5.4): while it is on, signed-in `user` accounts get
 * 503 MAINTENANCE everywhere except /me and /auth/*; admins keep working.
 * Stored as one settings row, key "maintenance": {"enabled": bool, "message": ?string}.
 */
final class MaintenanceMode
{
    public const SETTINGS_KEY = 'maintenance';
    public const MAX_MESSAGE = 300;

    /** @var array{enabled: bool, message: ?string}|null */
    private ?array $cache = null;

    public function __construct(private readonly SettingsRepository $settings)
    {
    }

    /** @return array{enabled: bool, message: ?string} */
    public function state(): array
    {
        if ($this->cache !== null) {
            return $this->cache;
        }
        $stored = $this->settings->get(self::SETTINGS_KEY, []);
        $stored = is_array($stored) ? $stored : [];
        $message = $stored['message'] ?? null;

        return $this->cache = [
            'enabled' => ($stored['enabled'] ?? false) === true,
            'message' => is_string($message) && trim($message) !== '' ? $message : null,
        ];
    }

    public function isOn(): bool
    {
        return $this->state()['enabled'];
    }

    public function forget(): void
    {
        $this->cache = null;
    }
}
