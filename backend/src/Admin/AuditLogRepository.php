<?php

declare(strict_types=1);

namespace App\Admin;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/**
 * Reads `audit_logs` for the admin console (spec 5.4, 11.5). Super admins see
 * every entry; an admin sees only their own (`actorId`).
 */
final class AuditLogRepository
{
    public const EXPORT_LIMIT = 10000;

    public function __construct(private readonly Connection $db)
    {
    }

    /**
     * @param array{actor: ?string, action: ?string, target: ?string, from: ?string, to: ?string} $filters
     * @return array{items: list<array<string, mixed>>, total: int} items in the `AuditLogEntry` shape
     */
    public function page(array $filters, ?int $actorId, int $page, int $perPage): array
    {
        [$condition, $params] = self::where($filters, $actorId);
        $total = (int) $this->db->fetchOne(
            'SELECT COUNT(*) FROM audit_logs a LEFT JOIN users u ON u.id = a.actor_id WHERE ' . $condition,
            $params,
        );

        return ['items' => $this->rows($condition, $params, $perPage, ($page - 1) * $perPage), 'total' => $total];
    }

    /**
     * @param array{actor: ?string, action: ?string, target: ?string, from: ?string, to: ?string} $filters
     * @return list<array<string, mixed>>
     */
    public function export(array $filters, ?int $actorId): array
    {
        [$condition, $params] = self::where($filters, $actorId);

        return $this->rows($condition, $params, self::EXPORT_LIMIT, 0);
    }

    /**
     * @param array<string, mixed> $params
     * @return list<array<string, mixed>>
     */
    private function rows(string $condition, array $params, int $limit, int $offset): array
    {
        $rows = $this->db->fetchAllAssociative(
            'SELECT a.id, a.action, a.actor_role, a.target_type, a.target_id, a.reason, a.ip, a.meta, a.created_at,
                    u.uuid AS actor_uuid, u.first_name, u.last_name, u.email AS actor_email
             FROM audit_logs a LEFT JOIN users u ON u.id = a.actor_id
             WHERE ' . $condition . ' ORDER BY a.created_at DESC, a.id DESC LIMIT :limit OFFSET :offset',
            $params + ['limit' => $limit, 'offset' => $offset],
            ['limit' => ParameterType::INTEGER, 'offset' => ParameterType::INTEGER],
        );

        return array_map(static function (array $row): array {
            $meta = is_string($row['meta']) ? json_decode($row['meta'], true) : null;
            $ip = is_string($row['ip']) && $row['ip'] !== '' ? @inet_ntop($row['ip']) : false;

            return [
                'id' => (int) $row['id'],
                'action' => (string) $row['action'],
                'actor' => $row['actor_uuid'] === null ? null : [
                    'id' => (string) $row['actor_uuid'],
                    'name' => trim($row['first_name'] . ' ' . $row['last_name']),
                    'email' => (string) $row['actor_email'],
                    'role' => (string) ($row['actor_role'] ?? 'user'),
                ],
                'target_type' => $row['target_type'] === null ? null : (string) $row['target_type'],
                'target_id' => $row['target_id'] === null ? null : (string) $row['target_id'],
                'reason' => $row['reason'] === null ? null : (string) $row['reason'],
                'meta' => is_array($meta) && $meta !== [] ? $meta : null,
                'ip' => $ip === false ? null : $ip,
                'created_at' => AdminUserRepository::iso((string) $row['created_at']),
            ];
        }, $rows);
    }

    /**
     * @param array{actor: ?string, action: ?string, target: ?string, from: ?string, to: ?string} $filters
     * @return array{0: string, 1: array<string, mixed>}
     */
    private static function where(array $filters, ?int $actorId): array
    {
        $where = ['1 = 1'];
        $params = [];
        if ($actorId !== null) {
            $where[] = 'a.actor_id = :me';
            $params['me'] = $actorId;
        }
        if ($filters['actor'] !== null) {
            $where[] = 'u.email LIKE :actor';
            $params['actor'] = '%' . addcslashes(mb_strtolower($filters['actor']), '%_\\') . '%';
        }
        if ($filters['action'] !== null) {
            $where[] = 'a.action LIKE :action';
            $params['action'] = addcslashes($filters['action'], '%_\\') . '%';
        }
        if ($filters['target'] !== null) {
            $where[] = 'a.target_id = :target';
            $params['target'] = $filters['target'];
        }
        if ($filters['from'] !== null) {
            $where[] = 'a.created_at >= :from';
            $params['from'] = $filters['from'] . ' 00:00:00';
        }
        if ($filters['to'] !== null) {
            $where[] = 'a.created_at < :to';
            $params['to'] = (new \DateTimeImmutable($filters['to']))->modify('+1 day')->format('Y-m-d') . ' 00:00:00';
        }

        return [implode(' AND ', $where), $params];
    }
}
