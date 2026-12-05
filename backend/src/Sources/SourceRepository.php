<?php

declare(strict_types=1);

namespace App\Sources;

use App\Projects\Project;
use App\Security\ProjectPolicy;
use App\Shared\Clock\Clock;
use App\Shared\Exception\NotFoundException;
use App\Users\User;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;

final class SourceRepository
{
    public function __construct(
        private readonly Connection $db,
        private readonly Clock $clock,
        private readonly ProjectPolicy $policy,
    ) {
    }

    /** @return list<Source> */
    public function listForProject(User $user, Project $project, ?string $type, ?string $status): array
    {
        $this->assertCan($user, $project, 'view');
        $qb = $this->db->createQueryBuilder()
            ->select('s.*', 'p.uuid AS project_uuid')
            ->from('sources', 's')
            ->innerJoin('s', 'projects', 'p', 'p.id = s.project_id')
            ->where('s.project_id = :project')
            ->setParameter('project', $project->id)
            ->orderBy('s.created_at', 'ASC');
        if ($type !== null) {
            $qb->andWhere('s.source_type = :type')->setParameter('type', $type);
        }
        if ($status !== null) {
            $qb->andWhere('s.status = :status')->setParameter('status', $status);
        }

        return array_map(
            static fn (array $row): Source => Source::fromRow($row),
            $qb->fetchAllAssociative(),
        );
    }

    public function findByUuid(User $user, Project $project, string $uuid, string $ability = 'view'): ?Source
    {
        $this->assertCan($user, $project, $ability);
        if (!Uuid::isValid($uuid)) {
            return null;
        }
        $row = $this->db->fetchAssociative(
            'SELECT s.*, p.uuid AS project_uuid
             FROM sources s INNER JOIN projects p ON p.id = s.project_id
             WHERE s.uuid = :uuid AND s.project_id = :project',
            ['uuid' => strtolower($uuid), 'project' => $project->id],
        );

        return $row === false ? null : Source::fromRow($row);
    }

    public function hasDuplicate(User $user, Project $project, string $sha256): bool
    {
        $this->assertCan($user, $project, 'edit');

        return (bool) $this->db->fetchOne(
            'SELECT 1 FROM source_files sf
             INNER JOIN sources s ON s.id = sf.source_id
             WHERE s.project_id = :project AND sf.sha256 = :sha256
             LIMIT 1',
            ['project' => $project->id, 'sha256' => $sha256],
        );
    }

    /**
     * @param array{public_id: string, bytes: int, format: string, resource_type: string} $asset
     */
    public function createPdf(
        User $user,
        Project $project,
        string $uuid,
        string $title,
        string $sha256,
        string $mime,
        array $asset,
    ): Source {
        $this->assertCan($user, $project, 'edit');
        $now = $this->now();
        $this->db->beginTransaction();
        try {
            $this->db->insert('sources', [
                'uuid' => $uuid,
                'project_id' => $project->id,
                'added_by' => $user->id,
                'source_type' => 'pdf',
                'work_type' => 'other',
                'title' => $title,
                'authors' => json_encode([], JSON_THROW_ON_ERROR),
                'language' => $project->language,
                'status' => 'processing',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $sourceId = (int) $this->db->lastInsertId();
            $this->db->insert('source_files', [
                'source_id' => $sourceId,
                'ordinal' => 1,
                'kind' => 'pdf',
                'cloudinary_public_id' => $asset['public_id'],
                'mime' => $mime,
                'bytes' => $asset['bytes'],
                'sha256' => $sha256,
            ]);
            $this->db->commit();
        } catch (\Throwable $exception) {
            $this->db->rollBack();
            throw $exception;
        }

        return $this->findByUuid($user, $project, $uuid, 'view') ?? throw new \RuntimeException('Source vanished after creation.');
    }

    /**
     * A link or pasted-text source, processing until its `extract_source` job ends.
     *
     * @param 'url'|'text'|'discovered' $type
     * @param array<string, mixed> $columns title, authors, year, publisher, url, work_type
     */
    public function createPending(User $user, Project $project, string $uuid, string $type, array $columns): Source
    {
        $this->assertCan($user, $project, 'edit');
        $now = $this->now();
        $this->db->insert('sources', $columns + [
            'uuid' => $uuid,
            'project_id' => $project->id,
            'added_by' => $user->id,
            'source_type' => $type,
            'language' => $project->language,
            'status' => 'processing',
            'accessed_at' => $type === 'text' ? null : $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return $this->findByUuid($user, $project, $uuid, 'view') ?? throw new \RuntimeException('Source vanished after creation.');
    }

    public function hasLink(User $user, Project $project, string $url): bool
    {
        $this->assertCan($user, $project, 'edit');

        return (bool) $this->db->fetchOne(
            "SELECT 1 FROM sources WHERE project_id = ? AND source_type = 'url' AND url = ? LIMIT 1",
            [$project->id, $url],
        );
    }

    /** @return list<array{ordinal: int, kind: string, cloudinary_public_id: string, mime: ?string, bytes: int}> */
    public function filesFor(User $user, Project $project, Source $source): array
    {
        $this->assertCan($user, $project, 'view');
        $this->assertSourceBelongs($source, $project);

        return array_map(
            static fn (array $row): array => [
                'ordinal' => (int) $row['ordinal'],
                'kind' => (string) $row['kind'],
                'cloudinary_public_id' => (string) $row['cloudinary_public_id'],
                'mime' => $row['mime'] === null ? null : (string) $row['mime'],
                'bytes' => (int) $row['bytes'],
            ],
            $this->db->fetchAllAssociative(
                'SELECT ordinal, kind, cloudinary_public_id, mime, bytes
                 FROM source_files WHERE source_id = :source ORDER BY ordinal',
                ['source' => $source->id],
            ),
        );
    }

    /** @param array<string, mixed> $values */
    public function updateMetadata(User $user, Project $project, Source $source, array $values): Source
    {
        $this->assertCan($user, $project, 'edit');
        $this->assertSourceBelongs($source, $project);
        $allowed = ['title', 'authors', 'year', 'venue', 'publisher', 'page_range', 'doi', 'work_type'];
        $columns = array_intersect_key($values, array_flip($allowed));
        if (isset($columns['authors'])) {
            $columns['authors'] = json_encode($columns['authors'], JSON_THROW_ON_ERROR);
        }
        if ($columns !== []) {
            $columns['updated_at'] = $this->now();
            $this->db->update('sources', $columns, ['id' => $source->id]);
        }

        return $this->findByUuid($user, $project, $source->uuid) ?? throw new NotFoundException();
    }

    public function delete(User $user, Project $project, Source $source): void
    {
        $this->assertCan($user, $project, 'edit');
        $this->assertSourceBelongs($source, $project);
        $this->db->delete('sources', ['id' => $source->id]);
    }

    public function markProcessing(User $user, Project $project, Source $source): void
    {
        $this->assertCan($user, $project, 'edit');
        $this->assertSourceBelongs($source, $project);
        $this->db->update('sources', [
            'status' => 'processing',
            'error_code' => null,
            'error_message' => null,
            'updated_at' => $this->now(),
        ], ['id' => $source->id]);
    }

    public function fileForRetry(User $user, Project $project, Source $source): ?string
    {
        $this->assertCan($user, $project, 'edit');
        $this->assertSourceBelongs($source, $project);
        $publicId = $this->db->fetchOne(
            'SELECT cloudinary_public_id FROM source_files WHERE source_id = :source AND kind = :kind ORDER BY ordinal LIMIT 1',
            ['source' => $source->id, 'kind' => 'pdf'],
        );

        return is_string($publicId) ? $publicId : null;
    }

    private function assertCan(User $user, Project $project, string $ability): void
    {
        if (!$this->policy->can($user, $ability, $project)) {
            throw new NotFoundException();
        }
    }

    private function assertSourceBelongs(Source $source, Project $project): void
    {
        if ($source->projectId !== $project->id) {
            throw new NotFoundException();
        }
    }

    private function now(): string
    {
        return $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.v');
    }
}
