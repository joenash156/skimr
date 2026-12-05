<?php

declare(strict_types=1);

namespace App\Admin;

use Doctrine\DBAL\Connection;

/** The usage dashboard (spec 5.4): read-only aggregates, UTC days. */
final class AdminStatsRepository
{
    public function __construct(private readonly Connection $db)
    {
    }

    /** @return array<string, mixed> the `AdminStats` shape */
    public function stats(int $days, \DateTimeImmutable $now): array
    {
        $today = $now->setTimezone(new \DateTimeZone('UTC'))->setTime(0, 0);
        $first = $today->modify('-' . ($days - 1) . ' days');
        $since = $first->format('Y-m-d H:i:s');

        $signups = [];
        for ($day = $first; $day <= $today; $day = $day->modify('+1 day')) {
            $signups[$day->format('Y-m-d')] = 0;
        }
        foreach ($this->db->fetchAllAssociative(
            'SELECT DATE(created_at) AS day, COUNT(*) AS n FROM users WHERE created_at >= ? GROUP BY DATE(created_at)',
            [$since],
        ) as $row) {
            if (isset($signups[(string) $row['day']])) {
                $signups[(string) $row['day']] = (int) $row['n'];
            }
        }

        $sources = $this->db->fetchAllAssociative(
            "SELECT s.source_type AS type,
                    SUM(s.status IN ('ready', 'abstract_only')) AS ready,
                    SUM(s.status IN ('failed', 'unreadable')) AS failed
             FROM sources s
             WHERE s.updated_at >= ? AND s.status IN ('ready', 'abstract_only', 'failed', 'unreadable')
             GROUP BY s.source_type ORDER BY s.source_type",
            [$since],
        );
        $providers = $this->db->fetchAllAssociative(
            "SELECT u.provider,
                    SUM(u.outcome = 'ok') AS ok, SUM(u.outcome = 'fallback') AS fallback, SUM(u.outcome = 'failed') AS failed
             FROM ai_usage u JOIN ai_jobs j ON j.id = u.job_id
             WHERE j.created_at >= ? GROUP BY u.provider ORDER BY u.provider",
            [$since],
        );
        $jobs = $this->db->fetchAssociative(
            "SELECT COUNT(*) AS total, COALESCE(SUM(status = 'failed'), 0) AS failed
             FROM ai_jobs WHERE finished_at >= ? AND status IN ('succeeded', 'failed')",
            [$since],
        ) ?: ['total' => 0, 'failed' => 0];
        $total = (int) $jobs['total'];

        return [
            'days' => $days,
            'totals' => [
                'users' => (int) $this->db->fetchOne("SELECT COUNT(*) FROM users WHERE status <> 'deleted'"),
                'new_users' => array_sum($signups),
                'projects' => (int) $this->db->fetchOne('SELECT COUNT(*) FROM projects WHERE deleted_at IS NULL'),
                'sources' => (int) $this->db->fetchOne('SELECT COUNT(*) FROM sources'),
            ],
            'signups_per_day' => array_map(static fn (string $day, int $count): array => ['day' => $day, 'count' => $count], array_keys($signups), $signups),
            'sources_by_type' => array_map(static fn (array $row): array => [
                'type' => (string) $row['type'],
                'ready' => (int) $row['ready'],
                'failed' => (int) $row['failed'],
            ], $sources),
            'ai_calls_by_provider' => array_map(static fn (array $row): array => [
                'provider' => (string) $row['provider'],
                'ok' => (int) $row['ok'],
                'fallback' => (int) $row['fallback'],
                'failed' => (int) $row['failed'],
            ], $providers),
            'jobs' => [
                'total' => $total,
                'failed' => (int) $jobs['failed'],
                'failure_rate' => $total === 0 ? 0 : round((int) $jobs['failed'] / $total, 4),
            ],
        ];
    }
}
