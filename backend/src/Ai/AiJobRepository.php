<?php

declare(strict_types=1);

namespace App\Ai;

use App\Projects\Project;
use App\Shared\Clock\Clock;
use App\Sources\Source;
use App\Users\User;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;

final class AiJobRepository
{
    public function __construct(
        private readonly Connection $db,
        private readonly Clock $clock,
    ) {
    }

    /**
     * A job on one source (extract_source) or on the whole project (cluster_project, synthesize, ...).
     *
     * @param array<string, mixed> $payload
     */
    public function create(User $user, Project $project, ?Source $source, string $type, array $payload): Job
    {
        $now = $this->now();
        $storedPayload = self::storedPayload($payload);
        $this->db->insert('ai_jobs', [
            'uuid' => Uuid::uuid4()->toString(),
            'user_id' => $user->id,
            'project_id' => $project->id,
            'source_id' => $source?->id,
            'type' => $type,
            'status' => 'queued',
            'attempts' => 0,
            'progress' => 0,
            'input_hash' => hash('sha256', json_encode($storedPayload, JSON_THROW_ON_ERROR)),
            'payload' => json_encode($storedPayload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return $this->findById((int) $this->db->lastInsertId()) ?? throw new \RuntimeException('Job vanished after creation.');
    }

    public function findByUuid(string $uuid): ?Job
    {
        if (!Uuid::isValid($uuid)) {
            return null;
        }
        $row = $this->db->fetchAssociative(
            'SELECT j.*, s.uuid AS source_uuid
             FROM ai_jobs j LEFT JOIN sources s ON s.id = j.source_id
             WHERE j.uuid = :uuid',
            ['uuid' => strtolower($uuid)],
        );

        return $row === false ? null : Job::fromRow($row);
    }

    public function findById(int $id): ?Job
    {
        $row = $this->db->fetchAssociative(
            'SELECT j.*, s.uuid AS source_uuid
             FROM ai_jobs j LEFT JOIN sources s ON s.id = j.source_id
             WHERE j.id = :id',
            ['id' => $id],
        );

        return $row === false ? null : Job::fromRow($row);
    }

    public function latestForSource(int $sourceId): ?Job
    {
        $row = $this->db->fetchAssociative(
            'SELECT j.*, s.uuid AS source_uuid
             FROM ai_jobs j LEFT JOIN sources s ON s.id = j.source_id
             WHERE j.source_id = :source ORDER BY j.id DESC LIMIT 1',
            ['source' => $sourceId],
        );

        return $row === false ? null : Job::fromRow($row);
    }

    /** The newest project-level job of a type (themes, synthesis, ...), whatever its state. */
    public function latestForProject(int $projectId, string $type): ?Job
    {
        $row = $this->db->fetchAssociative(
            'SELECT j.*, NULL AS source_uuid FROM ai_jobs j
             WHERE j.project_id = :project AND j.type = :type AND j.source_id IS NULL
             ORDER BY j.id DESC LIMIT 1',
            ['project' => $projectId, 'type' => $type],
        );

        return $row === false ? null : Job::fromRow($row);
    }

    /** The newest finished-and-saved project-level job of a type. */
    public function latestSucceededForProject(int $projectId, string $type): ?Job
    {
        $row = $this->db->fetchAssociative(
            "SELECT j.*, NULL AS source_uuid FROM ai_jobs j
             WHERE j.project_id = :project AND j.type = :type AND j.source_id IS NULL AND j.status = 'succeeded'
             ORDER BY j.id DESC LIMIT 1",
            ['project' => $projectId, 'type' => $type],
        );

        return $row === false ? null : Job::fromRow($row);
    }

    public function sourcePublicId(Job $job): ?string
    {
        $publicId = $this->db->fetchOne(
            'SELECT cloudinary_public_id FROM source_files WHERE source_id = :source AND kind = :kind ORDER BY ordinal LIMIT 1',
            ['source' => $job->sourceId, 'kind' => 'pdf'],
        );

        return is_string($publicId) ? $publicId : null;
    }

    public function submitted(Job $job, string $remoteId): Job
    {
        $this->db->executeStatement(
            'UPDATE ai_jobs SET status = :status, remote_job_id = :remote, attempts = attempts + 1,
                started_at = COALESCE(started_at, :started), updated_at = :updated
             WHERE id = :id',
            [
                'status' => 'running',
                'remote' => $remoteId,
                'started' => $this->now(),
                'updated' => $this->now(),
                'id' => $job->id,
            ],
        );

        return $this->findById($job->id) ?? throw new \RuntimeException('Job vanished after submission.');
    }

    /** @param array<string, mixed> $payload */
    public function replacePayload(Job $job, array $payload): void
    {
        $storedPayload = self::storedPayload($payload);
        $this->db->update('ai_jobs', [
            'payload' => json_encode($storedPayload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'input_hash' => hash('sha256', json_encode($storedPayload, JSON_THROW_ON_ERROR)),
            'updated_at' => $this->now(),
        ], ['id' => $job->id]);
    }

    public function markPolled(Job $job): void
    {
        $this->db->update('ai_jobs', [
            'last_polled_at' => $this->now(),
            'updated_at' => $this->now(),
        ], ['id' => $job->id]);
    }

    public function updateProgress(Job $job, string $status, int $progress): Job
    {
        $this->db->update('ai_jobs', [
            'status' => $status,
            'progress' => max(0, min(100, $progress)),
            'updated_at' => $this->now(),
        ], ['id' => $job->id]);

        return $this->findById($job->id) ?? throw new \RuntimeException('Job vanished during polling.');
    }

    public function succeed(Job $job): Job
    {
        $now = $this->now();
        $this->db->update('ai_jobs', [
            'status' => 'succeeded',
            'progress' => 100,
            'error_code' => null,
            'finished_at' => $now,
            'updated_at' => $now,
        ], ['id' => $job->id]);

        return $this->findById($job->id) ?? throw new \RuntimeException('Job vanished after completion.');
    }

    public function fail(Job $job, string $errorCode): Job
    {
        $now = $this->now();
        $this->db->update('ai_jobs', [
            'status' => 'failed',
            'error_code' => $errorCode,
            'finished_at' => $now,
            'updated_at' => $now,
        ], ['id' => $job->id]);

        return $this->findById($job->id) ?? throw new \RuntimeException('Job vanished after failure.');
    }

    /** @param list<array<string, mixed>> $usage */
    public function recordUsage(Job $job, array $usage): void
    {
        foreach ($usage as $item) {
            $provider = $item['provider'] ?? null;
            if (!is_string($provider) || $provider === '') {
                continue;
            }
            $this->db->insert('ai_usage', [
                'job_id' => $job->id,
                'user_id' => $job->userId,
                'provider' => mb_substr($provider, 0, 40),
                'model' => is_string($item['model'] ?? null) ? mb_substr($item['model'], 0, 120) : 'unknown',
                'tokens_in' => max(0, (int) ($item['tokens_in'] ?? 0)),
                'tokens_out' => max(0, (int) ($item['tokens_out'] ?? 0)),
                'latency_ms' => max(0, (int) ($item['latency_ms'] ?? 0)),
                'outcome' => self::outcome($item['outcome'] ?? null),
            ]);
        }
    }

    /**
     * The AI service reports detailed outcomes (`ok`, `server_error`,
     * `rate_limited`, ...); `ai_usage.outcome` keeps ok | fallback | failed.
     */
    private static function outcome(mixed $value): string
    {
        return match ($value) {
            'ok' => 'ok',
            'fallback' => 'fallback',
            default => 'failed',
        };
    }

    private function now(): string
    {
        return $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.v');
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private static function storedPayload(array $payload): array
    {
        if (is_array($payload['input'] ?? null)) {
            unset($payload['input']['file_url']);
        }

        return $payload;
    }
}
