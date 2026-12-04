<?php

declare(strict_types=1);

namespace App\Ai;

final class Job
{
    /** @param array<string, mixed> $payload */
    public function __construct(
        public readonly int $id,
        public readonly string $uuid,
        public readonly int $userId,
        public readonly ?int $projectId,
        public readonly ?int $sourceId,
        public readonly ?string $sourceUuid,
        public readonly string $type,
        public readonly string $status,
        public readonly ?string $remoteJobId,
        public readonly int $attempts,
        public readonly int $progress,
        public readonly ?string $errorCode,
        public readonly array $payload,
        public readonly ?\DateTimeImmutable $lastPolledAt,
        public readonly ?\DateTimeImmutable $startedAt,
        public readonly \DateTimeImmutable $createdAt,
        public readonly ?\DateTimeImmutable $finishedAt,
    ) {
    }

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        $payload = $row['payload'] ?? null;
        if (is_string($payload)) {
            $payload = json_decode($payload, true);
        }
        if (!is_array($payload)) {
            $payload = [];
        }

        return new self(
            id: (int) $row['id'],
            uuid: (string) $row['uuid'],
            userId: (int) $row['user_id'],
            projectId: isset($row['project_id']) ? (int) $row['project_id'] : null,
            sourceId: isset($row['source_id']) ? (int) $row['source_id'] : null,
            sourceUuid: isset($row['source_uuid']) ? (string) $row['source_uuid'] : null,
            type: (string) $row['type'],
            status: (string) $row['status'],
            remoteJobId: isset($row['remote_job_id']) ? (string) $row['remote_job_id'] : null,
            attempts: (int) $row['attempts'],
            progress: (int) $row['progress'],
            errorCode: isset($row['error_code']) ? (string) $row['error_code'] : null,
            payload: $payload,
            lastPolledAt: self::date($row['last_polled_at'] ?? null),
            startedAt: self::date($row['started_at'] ?? null),
            createdAt: self::date($row['created_at']) ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC')),
            finishedAt: self::date($row['finished_at'] ?? null),
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->uuid,
            'type' => $this->type,
            'status' => $this->status,
            'progress' => $this->progress,
            'error_code' => $this->errorCode,
            'source_id' => $this->sourceUuid,
            'created_at' => $this->createdAt->format(DATE_ATOM),
            'finished_at' => $this->finishedAt?->format(DATE_ATOM),
        ];
    }

    private static function date(mixed $value): ?\DateTimeImmutable
    {
        return $value === null || $value === ''
            ? null
            : new \DateTimeImmutable((string) $value, new \DateTimeZone('UTC'));
    }
}
