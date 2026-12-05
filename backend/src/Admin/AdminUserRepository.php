<?php

declare(strict_types=1);

namespace App\Admin;

use App\Shared\Settings\QuotaLimits;
use App\Users\User;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/** The admin console's reads over `users` (spec 5.4, F12), deleted accounts included. */
final class AdminUserRepository
{
    private const SUMMARY = 'SELECT u.id, u.uuid, u.first_name, u.last_name, u.other_names, u.email, u.role, u.status,
               u.email_verified_at, u.created_at, u.last_login_at,
               (SELECT COUNT(*) FROM projects p WHERE p.owner_id = u.id AND p.deleted_at IS NULL) AS project_count,
               (SELECT COUNT(*) FROM sources s WHERE s.added_by = u.id) AS source_count
        FROM users u';

    public function __construct(
        private readonly Connection $db,
        private readonly QuotaLimits $limits,
    ) {
    }

    /**
     * @param array{q: ?string, status: ?string, role: ?string, oldest_first: bool} $filters
     * @return array{items: list<array<string, mixed>>, total: int} items in the `AdminUser` shape
     */
    public function page(array $filters, bool $usersOnly, int $page, int $perPage): array
    {
        $where = ['1 = 1'];
        $params = [];
        if ($usersOnly) {
            $where[] = 'u.role = :only_role';
            $params['only_role'] = User::ROLE_USER;
        }
        if ($filters['role'] !== null) {
            $where[] = 'u.role = :role';
            $params['role'] = $filters['role'];
        }
        if ($filters['status'] !== null) {
            $where[] = 'u.status = :status';
            $params['status'] = $filters['status'];
        }
        if ($filters['q'] !== null) {
            $where[] = "(u.email LIKE :q OR CONCAT_WS(' ', u.first_name, u.other_names, u.last_name) LIKE :q)";
            $params['q'] = '%' . addcslashes($filters['q'], '%_\\') . '%';
        }
        $condition = implode(' AND ', $where);
        $total = (int) $this->db->fetchOne('SELECT COUNT(*) FROM users u WHERE ' . $condition, $params);
        $direction = $filters['oldest_first'] ? 'ASC' : 'DESC';
        $rows = $this->db->fetchAllAssociative(
            self::SUMMARY . ' WHERE ' . $condition . " ORDER BY u.created_at {$direction}, u.id {$direction} LIMIT :limit OFFSET :offset",
            $params + ['limit' => $perPage, 'offset' => ($page - 1) * $perPage],
            ['limit' => ParameterType::INTEGER, 'offset' => ParameterType::INTEGER],
        );

        return ['items' => array_map(self::summary(...), $rows), 'total' => $total];
    }

    /**
     * Every admin and super admin, newest first (deleted ones included).
     *
     * @return list<array<string, mixed>> the `AdminAccount` shape
     */
    public function adminAccounts(): array
    {
        $rows = $this->db->fetchAllAssociative(
            self::SUMMARY . " WHERE u.role IN ('admin', 'super_admin') ORDER BY u.created_at DESC, u.id DESC LIMIT 500",
        );

        return array_map(fn (array $row): array => self::summary($row) + ['invite_expires_at' => $this->inviteExpiry($row)], $rows);
    }

    /** @return array<string, mixed>|null the `AdminAccount` shape */
    public function adminAccount(int $userId): ?array
    {
        $row = $this->db->fetchAssociative(self::SUMMARY . ' WHERE u.id = ?', [$userId]);

        return $row === false ? null : self::summary($row) + ['invite_expires_at' => $this->inviteExpiry($row)];
    }

    /** @param array<string, mixed> $row */
    private function inviteExpiry(array $row): ?string
    {
        if ($row['status'] !== User::STATUS_INVITED) {
            return null;
        }
        $expires = $this->db->fetchOne(
            "SELECT MAX(expires_at) FROM user_tokens WHERE user_id = ? AND type = 'admin_invite' AND used_at IS NULL",
            [(int) $row['id']],
        );

        return is_string($expires) ? self::iso($expires) : null;
    }

    /** Deleted accounts too, so an admin can still open them. */
    public function findByUuid(string $uuid): ?User
    {
        $row = $this->db->fetchAssociative('SELECT * FROM users WHERE uuid = ?', [strtolower($uuid)]);

        return $row === false ? null : User::fromRow($row);
    }

    /** @return array<string, mixed>|null the `AdminUser` shape */
    public function summaryOf(int $userId): ?array
    {
        $row = $this->db->fetchAssociative(self::SUMMARY . ' WHERE u.id = ?', [$userId]);

        return $row === false ? null : self::summary($row);
    }

    /** @return array{ai_calls_today: int, ai_calls_limit: int, ai_calls_this_month: int, storage_bytes: int, storage_limit_bytes: int} */
    public function usage(int $userId, \DateTimeImmutable $now): array
    {
        $today = $now->setTimezone(new \DateTimeZone('UTC'));
        $row = $this->db->fetchAssociative(
            'SELECT COALESCE(SUM(CASE WHEN day = :today THEN ai_requests ELSE 0 END), 0) AS today,
                    COALESCE(SUM(ai_requests), 0) AS month
             FROM usage_counters WHERE user_id = :user AND day >= :month_start AND day <= :today',
            ['user' => $userId, 'today' => $today->format('Y-m-d'), 'month_start' => $today->format('Y-m-01')],
        );
        $storage = $this->db->fetchOne(
            'SELECT COALESCE(SUM(sf.bytes), 0) FROM source_files sf JOIN sources s ON s.id = sf.source_id WHERE s.added_by = ?',
            [$userId],
        );

        return [
            'ai_calls_today' => (int) ($row['today'] ?? 0),
            'ai_calls_limit' => $this->limits->get('ai_requests_per_day'),
            'ai_calls_this_month' => (int) ($row['month'] ?? 0),
            'storage_bytes' => (int) $storage,
            'storage_limit_bytes' => $this->limits->storageBytes(),
        ];
    }

    /**
     * Audit rows about this account (or its own sign-ins), newest first.
     *
     * @return list<array{id: int, action: string, actor_role: ?string, reason: ?string, created_at: string}>
     */
    public function auditTrail(User $user, int $limit): array
    {
        $rows = $this->db->fetchAllAssociative(
            "SELECT id, action, actor_role, reason, created_at FROM audit_logs
             WHERE (target_type = 'user' AND target_id = :uuid) OR (actor_id = :id AND action = 'auth.login.success')
             ORDER BY created_at DESC, id DESC LIMIT :limit",
            ['uuid' => $user->uuid, 'id' => $user->id, 'limit' => $limit],
            ['limit' => ParameterType::INTEGER, 'id' => ParameterType::INTEGER],
        );

        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'action' => (string) $row['action'],
            'actor_role' => $row['actor_role'] === null ? null : (string) $row['actor_role'],
            'reason' => $row['reason'] === null ? null : (string) $row['reason'],
            'created_at' => (string) $row['created_at'],
        ], $rows);
    }

    /** Clears today's daily counters; bytes_uploaded stays (storage is real usage, not a counter). */
    public function resetDailyCounters(int $userId, \DateTimeImmutable $now): void
    {
        $this->db->executeStatement(
            'UPDATE usage_counters SET ai_requests = 0, chat_messages = 0, links_added = 0, ocr_fallback_pages = 0
             WHERE user_id = ? AND day = ?',
            [$userId, $now->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d')],
        );
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function summary(array $row): array
    {
        return [
            'id' => (string) $row['uuid'],
            'first_name' => (string) $row['first_name'],
            'last_name' => (string) $row['last_name'],
            'other_names' => $row['other_names'] === null ? null : (string) $row['other_names'],
            'email' => (string) $row['email'],
            'role' => (string) $row['role'],
            'status' => (string) $row['status'],
            'email_verified' => $row['email_verified_at'] !== null,
            'project_count' => (int) $row['project_count'],
            'source_count' => (int) $row['source_count'],
            'created_at' => self::iso((string) $row['created_at']),
            'last_login_at' => $row['last_login_at'] === null ? null : self::iso((string) $row['last_login_at']),
        ];
    }

    public static function iso(string $time): string
    {
        return (new \DateTimeImmutable($time, new \DateTimeZone('UTC')))->format(DATE_ATOM);
    }
}
