<?php

declare(strict_types=1);

namespace App\Projects;

use App\Shared\Clock\Clock;
use App\Users\User;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;

final class ProjectRepository
{
    public function __construct(
        private readonly Connection $db,
        private readonly Clock $clock,
    ) {
    }

    public function findByUuid(string $uuid, ?int $viewerUserId = null): ?Project
    {
        if (!Uuid::isValid($uuid)) {
            return null;
        }

        $row = $this->db->fetchAssociative(
            'SELECT p.*,
                CASE WHEN p.owner_id = :viewer THEN \'owner\' ELSE pm.role END AS member_role,
                (SELECT COUNT(*) FROM sources s WHERE s.project_id = p.id) AS source_count,
                (SELECT COUNT(*) FROM sources s WHERE s.project_id = p.id AND s.status = \'ready\') AS ready_count,
                (SELECT COUNT(*) FROM sources s WHERE s.project_id = p.id AND s.status = \'processing\') AS processing_count
             FROM projects p
             LEFT JOIN project_members pm ON pm.project_id = p.id AND pm.user_id = :viewer AND pm.status = \'accepted\'
             WHERE p.uuid = :uuid AND p.deleted_at IS NULL',
            ['uuid' => strtolower($uuid), 'viewer' => $viewerUserId ?? 0],
        );

        return $row === false ? null : Project::fromRow($row);
    }

    public function findById(int $id): ?Project
    {
        $row = $this->db->fetchAssociative(
            'SELECT * FROM projects WHERE id = :id AND deleted_at IS NULL',
            ['id' => $id],
        );

        return $row === false ? null : Project::fromRow($row);
    }

    /**
     * @return array{items: list<Project>, total: int}
     */
    public function findForUser(
        User $user,
        int $page,
        int $perPage,
        string $status,
        ?string $query,
        string $sort,
        string $scope,
    ): array
    {
        $qb = $this->db->createQueryBuilder()
            ->select(
                'p.*',
                'CASE WHEN p.owner_id = :user THEN \'owner\' ELSE pm.role END AS member_role',
                '(SELECT COUNT(*) FROM sources s WHERE s.project_id = p.id) AS source_count',
                '(SELECT COUNT(*) FROM sources s WHERE s.project_id = p.id AND s.status = \'ready\') AS ready_count',
                '(SELECT COUNT(*) FROM sources s WHERE s.project_id = p.id AND s.status = \'processing\') AS processing_count',
            )
            ->from('projects', 'p')
            ->leftJoin('p', 'project_members', 'pm', 'pm.project_id = p.id AND pm.user_id = :user AND pm.status = \'accepted\'')
            ->where('(p.owner_id = :user OR pm.user_id IS NOT NULL)')
            ->andWhere('p.deleted_at IS NULL')
            ->andWhere('p.status = :status')
            ->setParameter('user', $user->id)
            ->setParameter('status', $status);

        if ($scope === 'mine') {
            $qb->andWhere('p.owner_id = :user');
        } elseif ($scope === 'shared') {
            $qb->andWhere('pm.user_id IS NOT NULL');
        }
        if ($query !== null) {
            $qb->andWhere('(p.title LIKE :query OR p.research_question LIKE :query)')
                ->setParameter('query', '%' . addcslashes($query, '%_\\') . '%');
        }

        $sortColumn = match ($sort) {
            'created' => 'p.created_at',
            'title' => 'p.title',
            default => 'p.updated_at',
        };
        $qb->orderBy($sortColumn, $sort === 'title' ? 'ASC' : 'DESC')
            ->setFirstResult(($page - 1) * $perPage)
            ->setMaxResults($perPage);

        $rows = $qb->fetchAllAssociative();
        $countQb = $this->db->createQueryBuilder()
            ->select('COUNT(DISTINCT p.id)')
            ->from('projects', 'p')
            ->leftJoin('p', 'project_members', 'pm', 'pm.project_id = p.id AND pm.user_id = :user AND pm.status = \'accepted\'')
            ->where('(p.owner_id = :user OR pm.user_id IS NOT NULL)')
            ->andWhere('p.deleted_at IS NULL')
            ->andWhere('p.status = :status')
            ->setParameter('user', $user->id)
            ->setParameter('status', $status);
        if ($scope === 'mine') {
            $countQb->andWhere('p.owner_id = :user');
        } elseif ($scope === 'shared') {
            $countQb->andWhere('pm.user_id IS NOT NULL');
        }
        if ($query !== null) {
            $countQb->andWhere('(p.title LIKE :query OR p.research_question LIKE :query)')
                ->setParameter('query', '%' . addcslashes($query, '%_\\') . '%');
        }
        $count = $countQb->fetchOne();

        return [
            'items' => array_map(static fn (array $row): Project => Project::fromRow($row), $rows),
            'total' => (int) $count,
        ];
    }

    /**
     * @return array{role: string, source_count: int, ready_count: int, processing_count: int}
     */
    public function summaryFor(Project $project, User $user): array
    {
        $row = $this->db->fetchAssociative(
            'SELECT CASE WHEN p.owner_id = :user THEN \'owner\' ELSE pm.role END AS member_role,
                (SELECT COUNT(*) FROM sources s WHERE s.project_id = p.id) AS source_count,
                (SELECT COUNT(*) FROM sources s WHERE s.project_id = p.id AND s.status = \'ready\') AS ready_count,
                (SELECT COUNT(*) FROM sources s WHERE s.project_id = p.id AND s.status = \'processing\') AS processing_count
             FROM projects p
             LEFT JOIN project_members pm ON pm.project_id = p.id AND pm.user_id = :user AND pm.status = \'accepted\'
             WHERE p.id = :project',
            ['user' => $user->id, 'project' => $project->id],
        );
        if ($row === false) {
            return ['role' => 'owner', 'source_count' => 0, 'ready_count' => 0, 'processing_count' => 0];
        }

        return [
            'role' => (string) ($row['member_role'] ?? 'viewer'),
            'source_count' => (int) $row['source_count'],
            'ready_count' => (int) $row['ready_count'],
            'processing_count' => (int) $row['processing_count'],
        ];
    }

    /** @param array<string, mixed> $values */
    public function create(int $ownerId, array $values): Project
    {
        $now = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.v');
        $uuid = Uuid::uuid4()->toString();
        $this->db->insert('projects', [
            'uuid' => $uuid,
            'owner_id' => $ownerId,
            'title' => (string) $values['title'],
            'research_question' => $values['research_question'],
            'discipline' => $values['discipline'],
            'language' => $values['language'],
            'status' => Project::STATUS_ACTIVE,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return $this->findByUuid($uuid)
            ?? throw new \RuntimeException('Project vanished right after insert.');
    }

    /** @param array<string, mixed> $values */
    public function update(Project $project, array $values): Project
    {
        $allowed = ['title', 'research_question', 'discipline', 'language', 'status'];
        $columns = array_intersect_key($values, array_flip($allowed));
        if ($columns !== []) {
            $columns['updated_at'] = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.v');
            $this->db->update('projects', $columns, ['id' => $project->id]);
        }

        return $this->findByUuid($project->uuid)
            ?? throw new \RuntimeException('Project vanished during update.');
    }

    public function softDelete(Project $project): void
    {
        $this->db->update('projects', [
            'deleted_at' => $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.v'),
            'updated_at' => $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.v'),
        ], ['id' => $project->id]);
    }
}
