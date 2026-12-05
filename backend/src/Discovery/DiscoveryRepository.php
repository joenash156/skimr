<?php

declare(strict_types=1);

namespace App\Discovery;

use App\Shared\Clock\Clock;
use Doctrine\DBAL\Connection;

/**
 * Storage for discovery (F16, F21) and the citation map (F13): the 7-day
 * `ai_cache`, discovered sources, suggested searches and citation results.
 */
final class DiscoveryRepository
{
    public const WEEK = 604800;

    public function __construct(
        private readonly Connection $db,
        private readonly Clock $clock,
    ) {
    }

    // ------------------------------------------------------------------- cache

    /** @return array<string, mixed>|null */
    public function cached(string $key): ?array
    {
        $row = $this->db->fetchAssociative(
            'SELECT result, created_at FROM ai_cache WHERE cache_key = ? AND expires_at > ?',
            [hash('sha256', $key), $this->now()],
        );
        if ($row === false) {
            return null;
        }
        $data = json_decode((string) $row['result'], true);

        return is_array($data) ? $data + ['_cached_at' => (string) $row['created_at']] : null;
    }

    /** @param array<string, mixed> $value */
    public function cache(string $key, string $type, array $value, int $ttl = self::WEEK): void
    {
        $now = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'));
        $this->db->executeStatement(
            'INSERT INTO ai_cache (cache_key, job_type, result, expires_at, created_at) VALUES (?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE job_type = VALUES(job_type), result = VALUES(result),
                expires_at = VALUES(expires_at), created_at = VALUES(created_at)',
            [
                hash('sha256', $key),
                $type,
                json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
                $now->modify('+' . $ttl . ' seconds')->format('Y-m-d H:i:s.v'),
                $now->format('Y-m-d H:i:s.v'),
            ],
        );
    }

    public function forget(string $key): void
    {
        $this->db->delete('ai_cache', ['cache_key' => hash('sha256', $key)]);
    }

    // ----------------------------------------------------------------- sources

    /** @return array{openalex: array<string, true>, doi: array<string, true>} what the project already has */
    public function projectKeys(int $projectId): array
    {
        $keys = ['openalex' => [], 'doi' => []];
        foreach ($this->db->fetchAllAssociative('SELECT openalex_id, doi FROM sources WHERE project_id = ?', [$projectId]) as $row) {
            if (is_string($row['openalex_id']) && $row['openalex_id'] !== '') {
                $keys['openalex'][strtoupper($row['openalex_id'])] = true;
            }
            $doi = Works::doi($row['doi']);
            if ($doi !== null) {
                $keys['doi'][$doi] = true;
            }
        }

        return $keys;
    }

    /** @return array{openalex_id: ?string, doi: ?string} */
    public function sourceIds(int $sourceId): array
    {
        $row = $this->db->fetchAssociative('SELECT openalex_id, doi FROM sources WHERE id = ?', [$sourceId]);

        return [
            'openalex_id' => is_array($row) ? Works::openAlexId($row['openalex_id']) : null,
            'doi' => is_array($row) ? Works::doi($row['doi']) : null,
        ];
    }

    public function saveOpenAlexId(int $sourceId, string $openAlexId): void
    {
        $this->db->update('sources', ['openalex_id' => $openAlexId], ['id' => $sourceId]);
    }

    // ------------------------------------------------------------ suggestions

    /** @param list<array{text: string, rationale: string}> $queries */
    public function saveSuggestions(int $projectId, array $queries): void
    {
        $this->cache('suggestions:' . $projectId, 'suggest_queries', ['queries' => $queries]);
    }

    /** @return array{queries: list<string>, generated_at: ?string} */
    public function suggestions(int $projectId): array
    {
        $cached = $this->cached('suggestions:' . $projectId);
        $queries = [];
        foreach (is_array($cached['queries'] ?? null) ? $cached['queries'] : [] as $query) {
            $text = is_array($query) ? ($query['text'] ?? null) : $query;
            if (is_string($text) && trim($text) !== '') {
                $queries[] = trim($text);
            }
        }

        return [
            'queries' => array_slice($queries, 0, 8),
            'generated_at' => isset($cached['_cached_at'])
                ? (new \DateTimeImmutable((string) $cached['_cached_at'], new \DateTimeZone('UTC')))->format(DATE_ATOM)
                : null,
        ];
    }

    /** @return list<string> the names of the latest themes */
    public function themeNames(int $projectId): array
    {
        return array_map('strval', $this->db->fetchFirstColumn(
            'SELECT name FROM themes WHERE project_id = ? AND run_no = (SELECT MAX(run_no) FROM themes WHERE project_id = ?) LIMIT 30',
            [$projectId, $projectId],
        ));
    }

    // --------------------------------------------------------------- citations

    /**
     * The sources the citation map is drawn from, each with its reference list.
     *
     * @return list<array<string, mixed>> the `citation_analysis` payload's `sources`
     */
    public function citationInput(int $projectId): array
    {
        $rows = $this->db->fetchAllAssociative(
            "SELECT id, doi, title, year, openalex_id FROM sources
             WHERE project_id = ? AND status IN ('ready', 'abstract_only') ORDER BY id LIMIT 200",
            [$projectId],
        );
        $sources = [];
        foreach ($rows as $row) {
            $references = [];
            foreach ($this->db->fetchAllAssociative(
                'SELECT id, raw_text, doi, title, year FROM source_references WHERE source_id = ? ORDER BY id LIMIT 500',
                [(int) $row['id']],
            ) as $reference) {
                $references[] = [
                    'reference_id' => (int) $reference['id'],
                    'raw_text' => mb_substr((string) $reference['raw_text'], 0, 2000),
                    'doi' => Works::doi($reference['doi']),
                    'title' => $reference['title'] === null ? null : mb_substr((string) $reference['title'], 0, 1000),
                    'year' => self::year($reference['year']),
                ];
            }
            $sources[] = [
                'source_id' => (int) $row['id'],
                'doi' => Works::doi($row['doi']),
                'title' => $row['title'] === null ? null : mb_substr((string) $row['title'], 0, 1000),
                'year' => self::year($row['year']),
                'openalex_id' => Works::openAlexId($row['openalex_id']),
                'references' => $references,
            ];
        }

        return $sources;
    }

    /** Changes whenever a source is added, removed, finishes or is edited. */
    public function citationFingerprint(int $projectId): string
    {
        $rows = $this->db->fetchAllAssociative(
            "SELECT id, updated_at FROM sources WHERE project_id = ? AND status IN ('ready', 'abstract_only') ORDER BY id",
            [$projectId],
        );

        return hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR));
    }

    /**
     * Saves a `citation_analysis` result: the edges, each source's worldwide
     * citation count, and the bridging scores (kept in the cache).
     *
     * @param array<string, mixed> $result
     */
    public function saveCitations(int $projectId, array $result): void
    {
        $sourceIds = array_map('intval', $this->db->fetchFirstColumn('SELECT id FROM sources WHERE project_id = ?', [$projectId]));
        $known = array_flip($sourceIds);
        $this->db->transactional(function (Connection $db) use ($projectId, $result, $known): void {
            $db->delete('citation_edges', ['project_id' => $projectId]);
            $db->executeStatement(
                'UPDATE source_references r JOIN sources s ON s.id = r.source_id SET r.matched_source_id = NULL WHERE s.project_id = ?',
                [$projectId],
            );
            foreach (is_array($result['edges'] ?? null) ? $result['edges'] : [] as $edge) {
                $citing = is_array($edge) ? ($edge['citing_source_id'] ?? null) : null;
                $cited = is_array($edge) ? ($edge['cited_source_id'] ?? null) : null;
                if (!is_int($citing) || !is_int($cited) || $citing === $cited || !isset($known[$citing], $known[$cited])) {
                    continue;
                }
                $confidence = $edge['confidence'] ?? null;
                $db->executeStatement(
                    'INSERT IGNORE INTO citation_edges (project_id, citing_source_id, cited_source_id, match_method, confidence) VALUES (?, ?, ?, ?, ?)',
                    [
                        $projectId,
                        $citing,
                        $cited,
                        in_array($edge['match_method'] ?? null, ['doi', 'title'], true) ? $edge['match_method'] : 'title',
                        is_int($confidence) || is_float($confidence) ? round(max(0.0, min(1.0, (float) $confidence)), 4) : null,
                    ],
                );
                if (is_int($edge['reference_id'] ?? null)) {
                    $db->executeStatement(
                        'UPDATE source_references SET matched_source_id = ? WHERE id = ? AND source_id = ?',
                        [$cited, $edge['reference_id'], $citing],
                    );
                }
            }
            foreach (is_array($result['cited_by'] ?? null) ? $result['cited_by'] : [] as $count) {
                $id = is_array($count) ? ($count['source_id'] ?? null) : null;
                $value = is_array($count) ? ($count['cited_by_count'] ?? null) : null;
                if (is_int($id) && isset($known[$id]) && is_int($value) && $value >= 0) {
                    $db->update('sources', ['cited_by_count' => $value], ['id' => $id, 'project_id' => $projectId]);
                }
            }
        });

        $betweenness = [];
        foreach (is_array($result['metrics'] ?? null) ? $result['metrics'] : [] as $metric) {
            $id = is_array($metric) ? ($metric['source_id'] ?? null) : null;
            $value = is_array($metric) ? ($metric['betweenness'] ?? null) : null;
            if (is_int($id) && isset($known[$id]) && (is_int($value) || is_float($value))) {
                $betweenness[(string) $id] = round(max(0.0, min(1.0, (float) $value)), 4);
            }
        }
        $this->cache('citations:' . $projectId, 'citation_analysis', ['betweenness' => $betweenness], 52 * self::WEEK);
    }

    /**
     * @return array{nodes: list<array<string, mixed>>, edges: list<array{source: string, target: string}>}
     */
    public function citationGraph(int $projectId): array
    {
        $rows = $this->db->fetchAllAssociative(
            "SELECT id, uuid, title, year, source_type, work_type, status, cited_by_count FROM sources
             WHERE project_id = ? AND status IN ('ready', 'abstract_only') ORDER BY id",
            [$projectId],
        );
        $themes = [];
        foreach ($this->db->fetchAllAssociative(
            'SELECT ts.source_id, t.uuid, t.name, ts.score FROM theme_sources ts JOIN themes t ON t.id = ts.theme_id
             WHERE t.project_id = ? AND t.run_no = (SELECT MAX(run_no) FROM themes WHERE project_id = ?)
             ORDER BY ts.score DESC',
            [$projectId, $projectId],
        ) as $row) {
            $themes[(int) $row['source_id']] ??= ['id' => $row['uuid'] === null ? null : (string) $row['uuid'], 'name' => (string) $row['name']];
        }
        $uuids = [];
        foreach ($rows as $row) {
            $uuids[(int) $row['id']] = (string) $row['uuid'];
        }
        $edges = [];
        $inDegree = [];
        foreach ($this->db->fetchAllAssociative(
            'SELECT citing_source_id, cited_source_id FROM citation_edges WHERE project_id = ? ORDER BY id',
            [$projectId],
        ) as $edge) {
            $from = (int) $edge['citing_source_id'];
            $to = (int) $edge['cited_source_id'];
            if (isset($uuids[$from], $uuids[$to])) {
                $edges[] = ['source' => $uuids[$from], 'target' => $uuids[$to]];
                $inDegree[$to] = ($inDegree[$to] ?? 0) + 1;
            }
        }
        $cached = $this->cached('citations:' . $projectId);
        $betweenness = is_array($cached['betweenness'] ?? null) ? $cached['betweenness'] : [];

        $nodes = [];
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            $score = $betweenness[(string) $id] ?? 0;
            $nodes[] = [
                'id' => (string) $row['uuid'],
                'title' => $row['title'] === null ? null : (string) $row['title'],
                'year' => self::year($row['year']),
                'source_type' => (string) $row['source_type'],
                'work_type' => (string) $row['work_type'],
                'status' => (string) $row['status'],
                'theme_id' => $themes[$id]['id'] ?? null,
                'theme_name' => $themes[$id]['name'] ?? null,
                'cited_by_count' => (int) $row['cited_by_count'],
                'in_degree' => $inDegree[$id] ?? 0,
                'betweenness' => is_int($score) || is_float($score) ? (float) $score : 0.0,
            ];
        }

        return ['nodes' => $nodes, 'edges' => $edges];
    }

    private static function year(mixed $value): ?int
    {
        $year = is_numeric($value) ? (int) $value : null;

        return $year !== null && $year >= 1000 && $year <= 2100 ? $year : null;
    }

    private function now(): string
    {
        return $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.v');
    }
}
