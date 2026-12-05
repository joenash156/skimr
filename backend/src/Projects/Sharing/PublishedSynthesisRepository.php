<?php

declare(strict_types=1);

namespace App\Projects\Sharing;

use Doctrine\DBAL\Connection;

/**
 * syntheses.is_public / public_slug / published_at (F19). A project has at most
 * one slug at a time: it moves to whichever version is published, and stays on
 * an unpublished version so the old link can answer 410 Gone.
 */
final class PublishedSynthesisRepository
{
    public function __construct(private readonly Connection $db)
    {
    }

    /** The project's link, whichever version holds it, published or not. */
    public function slugOfProject(int $projectId): ?string
    {
        $slug = $this->db->fetchOne(
            'SELECT public_slug FROM syntheses WHERE project_id = ? AND public_slug IS NOT NULL ORDER BY is_public DESC, id DESC LIMIT 1',
            [$projectId],
        );

        return is_string($slug) ? $slug : null;
    }

    public function slugExists(string $slug): bool
    {
        return $this->db->fetchOne('SELECT 1 FROM syntheses WHERE public_slug = ?', [$slug]) !== false;
    }

    /** Publishes one version and takes every other version of the project down. */
    public function publish(int $projectId, int $synthesisId, string $slug, \DateTimeImmutable $now): void
    {
        $this->db->transactional(function () use ($projectId, $synthesisId, $slug, $now): void {
            // The slug is unique, so free it on the other versions first.
            $this->db->executeStatement(
                'UPDATE syntheses SET is_public = 0, public_slug = NULL WHERE project_id = ? AND id <> ?',
                [$projectId, $synthesisId],
            );
            $this->db->update('syntheses', [
                'is_public' => 1,
                'public_slug' => $slug,
                'published_at' => $now->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.v'),
            ], ['id' => $synthesisId]);
        });
    }

    /** Keeps the slug: the page then answers 410, and publishing again brings the same link back. */
    public function unpublish(int $synthesisId): void
    {
        $this->db->update('syntheses', ['is_public' => 0], ['id' => $synthesisId]);
    }

    /**
     * The version behind a public link, whether or not it is still published.
     *
     * @return array{project_id: int, uuid: string, is_public: bool, published_at: ?string}|null
     */
    public function findBySlug(string $slug): ?array
    {
        $row = $this->db->fetchAssociative(
            'SELECT project_id, uuid, is_public, published_at FROM syntheses WHERE public_slug = ?',
            [$slug],
        );

        return $row === false ? null : [
            'project_id' => (int) $row['project_id'],
            'uuid' => (string) $row['uuid'],
            'is_public' => (bool) $row['is_public'],
            'published_at' => $row['published_at'] === null ? null : (string) $row['published_at'],
        ];
    }

    /**
     * Every page that is live now, for the sitemap.
     *
     * @return list<array{slug: string, published_at: string}>
     */
    public function allPublished(): array
    {
        $rows = $this->db->fetchAllAssociative(
            'SELECT s.public_slug, s.published_at FROM syntheses s
             JOIN projects p ON p.id = s.project_id AND p.deleted_at IS NULL
             WHERE s.is_public = 1 AND s.public_slug IS NOT NULL ORDER BY s.published_at DESC, s.id DESC',
        );

        return array_map(static fn (array $row): array => [
            'slug' => (string) $row['public_slug'],
            'published_at' => (string) $row['published_at'],
        ], $rows);
    }
}
