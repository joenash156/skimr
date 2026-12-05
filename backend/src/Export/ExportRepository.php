<?php

declare(strict_types=1);

namespace App\Export;

use Doctrine\DBAL\Connection;

final class ExportRepository
{
    public function __construct(private readonly Connection $db)
    {
    }

    /**
     * The project's usable sources (ready or abstract only), in the order added.
     *
     * @return list<array<string, mixed>> keyed fields: id (uuid), title, authors, year, venue,
     *                                   publisher, page_range, doi, url, accessed_at, abstract, work_type, source_type
     */
    public function sources(int $projectId): array
    {
        $rows = $this->db->fetchAllAssociative(
            "SELECT uuid, title, authors, year, venue, publisher, page_range, doi, url, accessed_at, abstract, work_type, source_type
             FROM sources WHERE project_id = ? AND status IN ('ready', 'abstract_only') ORDER BY created_at, id",
            [$projectId],
        );

        return array_map(static function (array $row): array {
            $authors = is_string($row['authors']) ? json_decode($row['authors'], true) : null;

            return [
                'id' => (string) $row['uuid'],
                'title' => $row['title'] === null || trim((string) $row['title']) === '' ? 'Untitled' : (string) $row['title'],
                'authors' => is_array($authors) ? array_values(array_filter($authors, 'is_array')) : [],
                'year' => $row['year'] === null ? null : (int) $row['year'],
                'venue' => $row['venue'] === null ? null : (string) $row['venue'],
                'publisher' => $row['publisher'] === null ? null : (string) $row['publisher'],
                'page_range' => $row['page_range'] === null || $row['page_range'] === '' ? null : (string) $row['page_range'],
                'doi' => $row['doi'] === null ? null : (string) $row['doi'],
                'url' => $row['url'] === null ? null : (string) $row['url'],
                'accessed_at' => $row['accessed_at'] === null ? null : (string) $row['accessed_at'],
                'abstract' => $row['abstract'] === null ? null : (string) $row['abstract'],
                'work_type' => (string) $row['work_type'],
                'source_type' => (string) $row['source_type'],
            ];
        }, $rows);
    }
}
