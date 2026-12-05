<?php

declare(strict_types=1);

namespace App\Notifications;

use Doctrine\DBAL\Connection;

/**
 * The batching rule for "Your sources are ready" (spec 15.2): the sources a
 * user added to a project are reported together, once the last of their
 * processing jobs has finished, and each finished job is reported only once.
 */
final class SourceBatchRepository
{
    public function __construct(private readonly Connection $db)
    {
    }

    /**
     * Claims the batch when nothing of the user's is still processing in the
     * project; otherwise returns [] and leaves it for the last job to claim.
     *
     * @return list<array{id: string, title: ?string, status: string}> the batch's sources, in the order added
     */
    public function claimFinished(int $userId, int $projectId, \DateTimeImmutable $now): array
    {
        return $this->db->transactional(function (Connection $db) use ($userId, $projectId, $now): array {
            // Locks the user's source jobs in this project, so two jobs finishing together claim the batch once.
            $jobs = $db->fetchAllAssociative(
                "SELECT id, status, notified_at FROM ai_jobs
                 WHERE user_id = ? AND project_id = ? AND type = 'extract_source' AND (notified_at IS NULL OR status IN ('queued', 'running'))
                 FOR UPDATE",
                [$userId, $projectId],
            );
            $ids = [];
            foreach ($jobs as $job) {
                if (in_array($job['status'], ['queued', 'running'], true)) {
                    return [];
                }
                $ids[] = (int) $job['id'];
            }
            if ($ids === []) {
                return [];
            }
            $db->executeStatement(
                'UPDATE ai_jobs SET notified_at = ? WHERE id IN (?)',
                [$now->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.v'), $ids],
                [\Doctrine\DBAL\ParameterType::STRING, \Doctrine\DBAL\ArrayParameterType::INTEGER],
            );
            $rows = $db->fetchAllAssociative(
                'SELECT DISTINCT s.id, s.uuid, s.title, s.status FROM ai_jobs j JOIN sources s ON s.id = j.source_id
                 WHERE j.id IN (?) ORDER BY s.id',
                [$ids],
                [\Doctrine\DBAL\ArrayParameterType::INTEGER],
            );

            return array_map(static fn (array $row): array => [
                'id' => (string) $row['uuid'],
                'title' => $row['title'] === null || trim((string) $row['title']) === '' ? null : (string) $row['title'],
                'status' => (string) $row['status'],
            ], $rows);
        });
    }
}
