<?php

declare(strict_types=1);

namespace App\Notifications;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Ramsey\Uuid\Uuid;

/** The `notifications` table: one row per in-app notification. */
final class NotificationRepository
{
    public function __construct(private readonly Connection $db)
    {
    }

    /** @param array<string, mixed> $data */
    public function create(int $userId, string $type, array $data, \DateTimeImmutable $now): void
    {
        $this->db->insert('notifications', [
            'uuid' => Uuid::uuid4()->toString(),
            'user_id' => $userId,
            'type' => $type,
            'data' => json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'created_at' => self::time($now),
        ]);
    }

    /** @return array{items: list<array<string, mixed>>, total: int} newest first, in the `Notification` shape */
    public function page(int $userId, bool $unreadOnly, int $page, int $perPage): array
    {
        $where = 'user_id = ?' . ($unreadOnly ? ' AND read_at IS NULL' : '');
        $total = (int) $this->db->fetchOne('SELECT COUNT(*) FROM notifications WHERE ' . $where, [$userId]);
        $rows = $this->db->fetchAllAssociative(
            'SELECT uuid, type, data, read_at, created_at FROM notifications WHERE ' . $where
            . ' ORDER BY created_at DESC, id DESC LIMIT ? OFFSET ?',
            [$userId, $perPage, ($page - 1) * $perPage],
            [ParameterType::INTEGER, ParameterType::INTEGER, ParameterType::INTEGER],
        );

        return ['items' => array_map(static function (array $row): array {
            $data = is_string($row['data']) ? json_decode($row['data'], true) : null;

            return [
                'id' => (string) $row['uuid'],
                'type' => (string) $row['type'],
                'data' => is_array($data) && $data !== [] ? $data : new \stdClass(),
                'read' => $row['read_at'] !== null,
                'created_at' => (new \DateTimeImmutable((string) $row['created_at'], new \DateTimeZone('UTC')))->format(DATE_ATOM),
            ];
        }, $rows), 'total' => $total];
    }

    public function unreadCount(int $userId): int
    {
        return (int) $this->db->fetchOne('SELECT COUNT(*) FROM notifications WHERE user_id = ? AND read_at IS NULL', [$userId]);
    }

    /** @param list<string>|null $uuids null marks every unread notification */
    public function markRead(int $userId, ?array $uuids, \DateTimeImmutable $now): void
    {
        if ($uuids === null) {
            $this->db->executeStatement('UPDATE notifications SET read_at = ? WHERE user_id = ? AND read_at IS NULL', [self::time($now), $userId]);

            return;
        }
        $this->db->executeStatement(
            'UPDATE notifications SET read_at = ? WHERE user_id = ? AND read_at IS NULL AND uuid IN (?)',
            [self::time($now), $userId, $uuids],
            [ParameterType::STRING, ParameterType::INTEGER, ArrayParameterType::STRING],
        );
    }

    private static function time(\DateTimeImmutable $now): string
    {
        return $now->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.v');
    }
}
