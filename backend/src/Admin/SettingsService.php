<?php

declare(strict_types=1);

namespace App\Admin;

use App\Security\Audit\AuditEvent;
use App\Security\Audit\AuditLogger;
use App\Shared\Exception\ValidationException;
use App\Shared\Settings\FeatureFlags;
use App\Shared\Settings\MaintenanceMode;
use App\Shared\Settings\QuotaLimits;
use App\Shared\Settings\SettingsRepository;
use App\Users\User;
use Doctrine\DBAL\Connection;

/**
 * The super admin's Settings (spec 5.4, F12): maintenance mode, feature
 * flags and quota defaults. Each group is one settings row; a PATCH merges
 * what was sent and writes one `settings.updated` audit row with the changes.
 */
final class SettingsService
{
    public function __construct(
        private readonly SettingsRepository $settings,
        private readonly MaintenanceMode $maintenance,
        private readonly FeatureFlags $features,
        private readonly QuotaLimits $quotas,
        private readonly AuditLogger $audit,
        private readonly Connection $db,
    ) {
    }

    /** @return array<string, mixed> the `AdminSettings` shape */
    public function current(): array
    {
        $updated = $this->db->fetchOne(
            'SELECT MAX(updated_at) FROM settings WHERE `key` IN (?, ?, ?)',
            [MaintenanceMode::SETTINGS_KEY, FeatureFlags::SETTINGS_KEY, QuotaLimits::SETTINGS_KEY],
        );

        return [
            'maintenance' => $this->maintenance->state(),
            'features' => $this->features->all(),
            'quotas' => $this->quotas->all(),
            'updated_at' => is_string($updated) ? AdminUserRepository::iso($updated) : null,
        ];
    }

    /**
     * @param array<string, mixed> $body the `AdminSettingsUpdate` body
     * @return array<string, mixed> the `AdminSettings` shape
     */
    public function update(User $actor, array $body, ?string $ip = null): array
    {
        $errors = [];
        $unknown = array_diff(array_keys($body), ['maintenance', 'features', 'quotas', 'reason']);
        foreach ($unknown as $key) {
            $errors[(string) $key] = 'validation.invalid';
        }
        $reason = $body['reason'] ?? null;
        if ($reason !== null && (!is_string($reason) || mb_strlen($reason) > 500)) {
            $errors['reason'] = 'validation.invalid';
        }

        $maintenance = $this->group($body, 'maintenance', $errors, function (string $key, mixed $value): mixed {
            return match ($key) {
                'enabled' => is_bool($value) ? $value : throw new \DomainException(),
                'message' => $value === null || (is_string($value) && mb_strlen($value) <= MaintenanceMode::MAX_MESSAGE)
                    ? (is_string($value) && trim($value) !== '' ? trim($value) : null)
                    : throw new \DomainException(),
                default => throw new \DomainException(),
            };
        });
        $features = $this->group($body, 'features', $errors, static function (string $key, mixed $value): mixed {
            return in_array($key, FeatureFlags::FLAGS, true) && is_bool($value) ? $value : throw new \DomainException();
        });
        $quotas = $this->group($body, 'quotas', $errors, static function (string $key, mixed $value): mixed {
            $bounds = QuotaLimits::BOUNDS[$key] ?? throw new \DomainException();

            return is_int($value) && $value >= $bounds[0] && $value <= $bounds[1] ? $value : throw new \DomainException();
        });
        if ($maintenance === null && $features === null && $quotas === null) {
            $errors['body'] ??= 'validation.required';
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }

        $changes = [];
        if ($maintenance !== null) {
            $changes['maintenance'] = $this->save(MaintenanceMode::SETTINGS_KEY, $this->maintenance->state(), $maintenance, $actor);
        }
        if ($features !== null) {
            $changes['features'] = $this->save(FeatureFlags::SETTINGS_KEY, $this->features->all(), $features, $actor);
        }
        if ($quotas !== null) {
            $changes['quotas'] = $this->save(QuotaLimits::SETTINGS_KEY, $this->quotas->all(), $quotas, $actor);
        }
        $this->maintenance->forget();
        $this->features->forget();
        $this->quotas->forget();

        $changes = array_filter($changes);
        if ($changes !== []) {
            $this->audit->log($actor, AuditEvent::SETTINGS_UPDATED, 'settings', implode(',', array_keys($changes)), is_string($reason) && trim($reason) !== '' ? trim($reason) : null, $changes, $ip);
        }

        return $this->current();
    }

    /**
     * Validates one group: an object whose keys pass $check.
     *
     * @param array<string, mixed> $body
     * @param array<string, string> $errors
     * @param callable(string, mixed): mixed $check throws \DomainException on a bad key or value
     * @return array<string, mixed>|null null when the group wasn't sent
     */
    private function group(array $body, string $name, array &$errors, callable $check): ?array
    {
        if (!array_key_exists($name, $body)) {
            return null;
        }
        $group = $body[$name];
        if (!is_array($group) || ($group !== [] && array_is_list($group))) {
            $errors[$name] = 'validation.invalid';

            return null;
        }
        $clean = [];
        foreach ($group as $key => $value) {
            try {
                $clean[(string) $key] = $check((string) $key, $value);
            } catch (\DomainException) {
                $errors[$name . '.' . $key] = 'validation.invalid';
            }
        }

        return $clean;
    }

    /**
     * Merges $patch into $before, stores the result and returns what changed.
     *
     * @param array<string, mixed> $before
     * @param array<string, mixed> $patch
     * @return array<string, array{from: mixed, to: mixed}>
     */
    private function save(string $key, array $before, array $patch, User $actor): array
    {
        $changed = [];
        foreach ($patch as $field => $value) {
            if (($before[$field] ?? null) !== $value) {
                $changed[$field] = ['from' => $before[$field] ?? null, 'to' => $value];
            }
        }
        if ($changed !== []) {
            $this->settings->set($key, array_merge($before, $patch), $actor->id);
        }

        return $changed;
    }
}
