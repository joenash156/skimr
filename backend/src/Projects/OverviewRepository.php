<?php

declare(strict_types=1);

namespace App\Projects;

use App\Shared\Clock\Clock;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/**
 * The numbers behind the Overview page (GET /me/overview). Everything is
 * scoped to projects the user owns or is an accepted member of, so a user
 * never counts anything in someone else's project.
 */
final class OverviewRepository
{
    public const DAYS = 30;

    public function __construct(
        private readonly Connection $db,
        private readonly Clock $clock,
    ) {
    }

    /**
     * @return array{
     *     projects: int, sources: int, ready_sources: int, findings: int, syntheses: int,
     *     sources_by_type: list<array{kind: string, count: int}>,
     *     sources_per_day: list<array{day: string, count: int}>
     * }
     */
    public function forUser(int $userId): array
    {
        $projects = $this->db->fetchAllAssociative(
            "SELECT p.id, p.status FROM projects p
             LEFT JOIN project_members m ON m.project_id = p.id AND m.user_id = ? AND m.status = 'accepted'
             WHERE p.deleted_at IS NULL AND (p.owner_id = ? OR m.user_id IS NOT NULL)",
            [$userId, $userId],
        );
        $ids = array_map(static fn (array $row): int => (int) $row['id'], $projects);
        $active = count(array_filter($projects, static fn (array $row): bool => $row['status'] === 'active'));

        $today = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->setTime(0, 0);
        $first = $today->modify('-' . (self::DAYS - 1) . ' days');
        $perDay = [];
        for ($day = $first; $day <= $today; $day = $day->modify('+1 day')) {
            $perDay[$day->format('Y-m-d')] = 0;
        }

        if ($ids === []) {
            return [
                'projects' => 0, 'sources' => 0, 'ready_sources' => 0, 'findings' => 0, 'syntheses' => 0,
                'sources_by_type' => [],
                'sources_per_day' => self::days($perDay),
            ];
        }

        $in = [$ids];
        $types = [ArrayParameterType::INTEGER];
        $totals = $this->db->fetchAssociative(
            "SELECT COUNT(*) AS total, COALESCE(SUM(status = 'ready'), 0) AS ready FROM sources WHERE project_id IN (?)",
            $in,
            $types,
        ) ?: ['total' => 0, 'ready' => 0];

        $byType = $this->db->fetchAllAssociative(
            "SELECT CASE WHEN source_type = 'text' THEN 'text'
                         WHEN status = 'abstract_only' THEN 'abstract_only'
                         ELSE work_type END AS kind,
                    COUNT(*) AS total
             FROM sources WHERE project_id IN (?)
             GROUP BY kind ORDER BY total DESC, kind ASC",
            $in,
            $types,
        );

        $days = $this->db->fetchAllAssociative(
            'SELECT DATE(created_at) AS day, COUNT(*) AS total FROM sources
             WHERE project_id IN (?) AND created_at >= ? GROUP BY DATE(created_at)',
            [$ids, $first->format('Y-m-d H:i:s')],
            [ArrayParameterType::INTEGER],
        );
        foreach ($days as $row) {
            $key = (string) $row['day'];
            if (array_key_exists($key, $perDay)) {
                $perDay[$key] = (int) $row['total'];
            }
        }

        return [
            'projects' => $active,
            'sources' => (int) $totals['total'],
            'ready_sources' => (int) $totals['ready'],
            'findings' => (int) $this->db->fetchOne('SELECT COUNT(*) FROM findings WHERE project_id IN (?)', $in, $types),
            'syntheses' => (int) $this->db->fetchOne('SELECT COUNT(*) FROM syntheses WHERE project_id IN (?)', $in, $types),
            'sources_by_type' => array_map(
                static fn (array $row): array => ['kind' => (string) $row['kind'], 'count' => (int) $row['total']],
                $byType,
            ),
            'sources_per_day' => self::days($perDay),
        ];
    }

    /**
     * @param array<string, int> $perDay
     * @return list<array{day: string, count: int}>
     */
    private static function days(array $perDay): array
    {
        $list = [];
        foreach ($perDay as $day => $count) {
            $list[] = ['day' => (string) $day, 'count' => $count];
        }

        return $list;
    }
}
