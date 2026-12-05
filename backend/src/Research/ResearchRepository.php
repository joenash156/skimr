<?php

declare(strict_types=1);

namespace App\Research;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/**
 * Read-side SQL for search, themes, methods and syntheses. Every method takes
 * a project id that the caller has already checked with ProjectPolicy.
 */
final class ResearchRepository
{
    public function __construct(private readonly Connection $db)
    {
    }

    /**
     * Passages of the project's ready sources, with their vectors.
     *
     * @return list<array{id: int, source_id: int, page: ?int, section_kind: ?string, text: string, vector: ?list<float>}>
     */
    public function readyChunks(int $projectId): array
    {
        $rows = $this->db->fetchAllAssociative(
            "SELECT c.id, c.source_id, c.page, c.section_kind, c.text, c.embedding
             FROM source_chunks c JOIN sources s ON s.id = c.source_id
             WHERE c.project_id = ? AND s.project_id = ? AND s.status IN ('ready', 'abstract_only')
             ORDER BY c.source_id, c.ordinal",
            [$projectId, $projectId],
        );

        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'source_id' => (int) $row['source_id'],
            'page' => $row['page'] === null ? null : (int) $row['page'],
            'section_kind' => $row['section_kind'] === null ? null : (string) $row['section_kind'],
            'text' => (string) $row['text'],
            'vector' => Vectors::unpack($row['embedding']),
        ], $rows);
    }

    /**
     * MySQL FULLTEXT over the project's ready passages (natural-language mode).
     *
     * @return list<int> chunk ids, best first
     */
    public function keywordChunkIds(int $projectId, string $query, int $limit = 50): array
    {
        $ids = $this->db->fetchFirstColumn(
            "SELECT c.id FROM source_chunks c JOIN sources s ON s.id = c.source_id
             WHERE c.project_id = ? AND s.status IN ('ready', 'abstract_only')
               AND MATCH(c.text) AGAINST (? IN NATURAL LANGUAGE MODE)
             ORDER BY MATCH(c.text) AGAINST (? IN NATURAL LANGUAGE MODE) DESC
             LIMIT " . max(1, $limit),
            [$projectId, $query, $query],
        );

        return array_map('intval', $ids);
    }

    /**
     * What a source chip needs (the `SourceRef` schema), by source id.
     *
     * @param list<int> $sourceIds
     * @return array<int, array<string, mixed>>
     */
    public function sourceRefs(array $sourceIds): array
    {
        if ($sourceIds === []) {
            return [];
        }
        $rows = $this->db->fetchAllAssociative(
            'SELECT id, uuid, title, source_type, work_type, status, year, authors FROM sources WHERE id IN (?)',
            [array_values(array_unique($sourceIds))],
            [ArrayParameterType::INTEGER],
        );
        $refs = [];
        foreach ($rows as $row) {
            $authors = is_string($row['authors']) ? json_decode($row['authors'], true) : null;
            $authors = is_array($authors) ? array_values(array_filter($authors, 'is_array')) : [];
            $first = $authors[0] ?? null;
            $firstName = is_array($first) ? (string) ($first['family'] ?? $first['given'] ?? '') : '';
            $refs[(int) $row['id']] = [
                'id' => (string) $row['uuid'],
                'title' => $row['title'] === null ? null : (string) $row['title'],
                'source_type' => (string) $row['source_type'],
                'work_type' => (string) $row['work_type'],
                'status' => (string) $row['status'],
                'year' => $row['year'] === null ? null : (int) $row['year'],
                'first_author' => $firstName === '' ? null : $firstName,
                'author_count' => count($authors),
            ];
        }

        return $refs;
    }

    /** @return list<int> ids of the project's ready sources */
    public function readySourceIds(int $projectId): array
    {
        return array_map('intval', $this->db->fetchFirstColumn(
            "SELECT id FROM sources WHERE project_id = ? AND status IN ('ready', 'abstract_only') ORDER BY created_at, id",
            [$projectId],
        ));
    }

    // ---------------------------------------------------------------- themes

    public function latestRunNo(int $projectId): int
    {
        return (int) $this->db->fetchOne('SELECT COALESCE(MAX(run_no), 0) FROM themes WHERE project_id = ?', [$projectId]);
    }

    /**
     * The latest run's themes, each with its sources (most typical first).
     *
     * @return list<array{id: int, uuid: string, name: string, description: ?string, user_renamed: bool, sources: list<array{source_id: int, score: float}>}>
     */
    public function latestThemes(int $projectId): array
    {
        $run = $this->latestRunNo($projectId);
        if ($run === 0) {
            return [];
        }
        $themes = $this->db->fetchAllAssociative(
            'SELECT id, uuid, name, description, user_renamed FROM themes WHERE project_id = ? AND run_no = ? ORDER BY id',
            [$projectId, $run],
        );
        if ($themes === []) {
            return [];
        }
        $members = $this->db->fetchAllAssociative(
            'SELECT ts.theme_id, ts.source_id, ts.score FROM theme_sources ts JOIN sources s ON s.id = ts.source_id
             WHERE ts.theme_id IN (?) ORDER BY ts.score DESC',
            [array_map(static fn (array $row): int => (int) $row['id'], $themes)],
            [ArrayParameterType::INTEGER],
        );
        $byTheme = [];
        foreach ($members as $member) {
            $byTheme[(int) $member['theme_id']][] = ['source_id' => (int) $member['source_id'], 'score' => (float) ($member['score'] ?? 0)];
        }

        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'uuid' => (string) $row['uuid'],
            'name' => (string) $row['name'],
            'description' => $row['description'] === null ? null : (string) $row['description'],
            'user_renamed' => (bool) $row['user_renamed'],
            'sources' => $byTheme[(int) $row['id']] ?? [],
        ], $themes);
    }

    /** @return array{id: int, project_id: int}|null */
    public function themeByUuid(int $projectId, string $uuid): ?array
    {
        $row = $this->db->fetchAssociative('SELECT id, project_id FROM themes WHERE project_id = ? AND uuid = ?', [$projectId, strtolower($uuid)]);

        return $row === false ? null : ['id' => (int) $row['id'], 'project_id' => (int) $row['project_id']];
    }

    /** @param array<string, mixed> $values */
    public function updateTheme(int $themeId, array $values): void
    {
        $this->db->update('themes', $values, ['id' => $themeId]);
    }

    /** Moves the other theme's sources into this one (keeping each source once) and deletes it. */
    public function mergeThemes(int $intoId, int $otherId): void
    {
        $this->db->transactional(function () use ($intoId, $otherId): void {
            $this->db->executeStatement(
                'INSERT IGNORE INTO theme_sources (theme_id, source_id, score) SELECT ?, source_id, score FROM theme_sources WHERE theme_id = ?',
                [$intoId, $otherId],
            );
            $this->db->delete('themes', ['id' => $otherId]);
        });
    }

    /**
     * Representative findings of some sources: key findings first.
     *
     * @param list<int> $sourceIds
     * @return list<array<string, mixed>>
     */
    public function findingsOf(array $sourceIds, int $limitPerSource = 1): array
    {
        $found = [];
        foreach ($sourceIds as $sourceId) {
            $rows = $this->db->fetchAllAssociative(
                "SELECT f.id, f.source_id, f.text, f.quote, f.page, f.needs_review, c.section_kind
                 FROM findings f LEFT JOIN source_chunks c ON c.id = f.chunk_id
                 WHERE f.source_id = ? AND (f.kind IS NULL OR f.kind <> 'synthesis')
                 ORDER BY f.kind = 'key_finding' DESC, f.id
                 LIMIT " . max(1, $limitPerSource),
                [$sourceId],
            );
            array_push($found, ...$rows);
        }

        return $found;
    }

    // --------------------------------------------------------------- methods

    /**
     * One row per ready source: its methods row and method findings.
     *
     * @return list<array{source_id: int, methods_status: ?string, methods: ?array<string, mixed>, evidence: array<string, array{text: string, quote: string, page: ?int}>, key_finding: ?array{text: string, quote: string, page: ?int}}>
     */
    public function methodsTable(int $projectId): array
    {
        $sources = $this->db->fetchAllAssociative(
            "SELECT s.id, s.methods_status, m.design, m.sample_size, m.countries, m.period_start, m.period_end,
                    m.data_collection, m.analysis, m.population, m.source_id AS has_methods
             FROM sources s LEFT JOIN source_methods m ON m.source_id = s.id
             WHERE s.project_id = ? AND s.status = 'ready' ORDER BY s.created_at, s.id",
            [$projectId],
        );
        $rows = [];
        foreach ($sources as $source) {
            $id = (int) $source['id'];
            $evidence = [];
            $keyFinding = null;
            foreach ($this->db->fetchAllAssociative(
                "SELECT kind, text, quote, page FROM findings WHERE source_id = ? AND (kind LIKE 'method\\_%' OR kind = 'key_finding') ORDER BY id",
                [$id],
            ) as $finding) {
                $entry = ['text' => (string) $finding['text'], 'quote' => (string) $finding['quote'], 'page' => $finding['page'] === null ? null : (int) $finding['page']];
                if ($finding['kind'] === 'key_finding') {
                    $keyFinding ??= $entry;
                } else {
                    $evidence[substr((string) $finding['kind'], 7)] ??= $entry;
                }
            }
            $rows[] = [
                'source_id' => $id,
                'methods_status' => $source['methods_status'] === null ? null : (string) $source['methods_status'],
                'methods' => $source['has_methods'] === null ? null : $source,
                'evidence' => $evidence,
                'key_finding' => $keyFinding,
            ];
        }

        return $rows;
    }

    /** @return list<int> ready sources whose method extraction failed because every LLM was down */
    public function sourcesNeedingMethods(int $projectId): array
    {
        return array_map('intval', $this->db->fetchFirstColumn(
            "SELECT id FROM sources WHERE project_id = ? AND status = 'ready' AND methods_status = 'failed' LIMIT 30",
            [$projectId],
        ));
    }

    /**
     * Methods and Results passages of a source (compare_methods input).
     *
     * @return list<array{chunk_id: int, section_kind: ?string, page: ?int, text: string}>
     */
    public function methodChunks(int $sourceId): array
    {
        $rows = $this->db->fetchAllAssociative(
            "SELECT id, section_kind, page, text FROM source_chunks
             WHERE source_id = ? AND section_kind IN ('methods', 'results')
             ORDER BY section_kind = 'methods' DESC, ordinal LIMIT 20",
            [$sourceId],
        );

        return array_map(static fn (array $row): array => [
            'chunk_id' => (int) $row['id'],
            'section_kind' => $row['section_kind'] === null ? null : (string) $row['section_kind'],
            'page' => $row['page'] === null ? null : (int) $row['page'],
            'text' => mb_substr((string) $row['text'], 0, 20000),
        ], $rows);
    }

    // ------------------------------------------------------------ syntheses

    /** @return list<array{id: int, uuid: string, version: int, language: string, created_at: string, dropped_count: int, is_public: bool, public_slug: ?string}> */
    public function syntheses(int $projectId): array
    {
        $rows = $this->db->fetchAllAssociative(
            'SELECT id, uuid, version, language, created_at, dropped_count, is_public, public_slug FROM syntheses
             WHERE project_id = ? ORDER BY version DESC',
            [$projectId],
        );

        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'uuid' => (string) $row['uuid'],
            'version' => (int) $row['version'],
            'language' => (string) $row['language'],
            'created_at' => (string) $row['created_at'],
            'dropped_count' => (int) $row['dropped_count'],
            'is_public' => (bool) $row['is_public'],
            'public_slug' => $row['public_slug'] === null ? null : (string) $row['public_slug'],
        ], $rows);
    }

    /**
     * A synthesis's items in reading order, with each finding's details.
     *
     * @return list<array<string, mixed>>
     */
    public function synthesisItems(int $synthesisId): array
    {
        return $this->db->fetchAllAssociative(
            'SELECT i.id, i.ordinal, i.kind, i.text, i.finding_id, t.uuid AS theme_uuid,
                    f.source_id, f.text AS finding_text, f.quote, f.page, f.needs_review, c.section_kind
             FROM synthesis_items i
             LEFT JOIN themes t ON t.id = i.theme_id
             LEFT JOIN findings f ON f.id = i.finding_id
             LEFT JOIN source_chunks c ON c.id = f.chunk_id
             WHERE i.synthesis_id = ? ORDER BY i.ordinal',
            [$synthesisId],
        );
    }

    /** @return array<int, list<int>> interpretation item id => supporting finding ids */
    public function supportOf(int $synthesisId): array
    {
        $rows = $this->db->fetchAllAssociative(
            'SELECT s.synthesis_item_id, s.finding_id FROM interpretation_support s
             JOIN synthesis_items i ON i.id = s.synthesis_item_id WHERE i.synthesis_id = ?',
            [$synthesisId],
        );
        $support = [];
        foreach ($rows as $row) {
            $support[(int) $row['synthesis_item_id']][] = (int) $row['finding_id'];
        }

        return $support;
    }

    /** @return array{id: int, uuid: string, version: int, language: string, created_at: string, dropped_count: int, is_public: bool, public_slug: ?string}|null */
    public function synthesisByUuid(int $projectId, string $uuid): ?array
    {
        foreach ($this->syntheses($projectId) as $synthesis) {
            if ($synthesis['uuid'] === strtolower($uuid)) {
                return $synthesis;
            }
        }

        return null;
    }

    /**
     * Replaces the editable layer of a synthesis: the ordered list of items
     * (ids kept for findings and interpretations, new rows for notes).
     *
     * @param list<array{id: ?int, kind: string, text: string, theme_id: ?int, finding_id: ?int}> $items
     */
    public function saveSynthesisOrder(int $synthesisId, array $items): void
    {
        $this->db->transactional(function () use ($synthesisId, $items): void {
            $keep = array_values(array_filter(array_map(static fn (array $item): ?int => $item['id'], $items)));
            if ($keep === []) {
                $this->db->delete('synthesis_items', ['synthesis_id' => $synthesisId]);
            } else {
                $this->db->executeStatement(
                    'DELETE FROM synthesis_items WHERE synthesis_id = ? AND id NOT IN (?)',
                    [$synthesisId, $keep],
                    [\Doctrine\DBAL\ParameterType::INTEGER, ArrayParameterType::INTEGER],
                );
            }
            // Two passes avoid clashing with ordinals still in use.
            foreach ($items as $index => $item) {
                if ($item['id'] !== null) {
                    $this->db->update('synthesis_items', ['ordinal' => 100000 + $index], ['id' => $item['id']]);
                }
            }
            foreach ($items as $index => $item) {
                if ($item['id'] === null) {
                    $this->db->insert('synthesis_items', [
                        'synthesis_id' => $synthesisId,
                        'theme_id' => $item['theme_id'],
                        'ordinal' => $index,
                        'kind' => $item['kind'],
                        'text' => $item['text'],
                        'finding_id' => $item['finding_id'],
                    ]);
                } else {
                    $this->db->update('synthesis_items', ['ordinal' => $index, 'text' => $item['text']], ['id' => $item['id']]);
                }
            }
        });
    }
}
