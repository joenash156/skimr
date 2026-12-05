<?php

declare(strict_types=1);

namespace App\Demo;

use App\Discovery\DiscoveryRepository;
use App\Projects\ProjectRepository;
use App\Shared\Clock\Clock;
use App\Users\User;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use RuntimeException;

/**
 * The demo project (spec 21: "pre-generate the demo project's results"). A
 * project built once with the real pipeline is exported to a JSON fixture;
 * seeding copies it into any database for any user, with new IDs, so the demo
 * never depends on free-tier AI quotas. Uploaded files are not copied: the
 * seeded sources keep their text, passages, findings and results.
 */
final class DemoProject
{
    public const FIXTURE = __DIR__ . '/../../resources/demo/ai-adoption-in-ghanaian-smes.json';
    private const FORMAT = 1;

    /** Per table: the columns copied, in insert order. Foreign keys are remapped on import. */
    private const SOURCE_COLUMNS = ['source_type', 'work_type', 'title', 'authors', 'year', 'venue', 'publisher', 'page_range', 'doi', 'openalex_id', 'url', 'accessed_at', 'abstract', 'language', 'cited_by_count', 'is_peer_reviewed', 'ocr_used', 'ocr_confidence', 'status', 'error_code', 'error_message', 'page_count', 'methods_status', 'created_at', 'updated_at'];

    public function __construct(
        private readonly Connection $db,
        private readonly ProjectRepository $projects,
        private readonly DiscoveryRepository $discovery,
        private readonly Clock $clock,
    ) {
    }

    /** @return array<string, mixed> the fixture */
    public function export(string $projectUuid): array
    {
        $project = $this->db->fetchAssociative('SELECT * FROM projects WHERE uuid = ? AND deleted_at IS NULL', [$projectUuid])
            ?: throw new RuntimeException('No such project.');
        $pid = (int) $project['id'];
        $sources = $this->db->fetchAllAssociative(
            "SELECT * FROM sources WHERE project_id = ? AND status IN ('ready', 'abstract_only') ORDER BY id",
            [$pid],
        );
        $sourceIds = array_map(static fn (array $row): int => (int) $row['id'], $sources);
        if ($sourceIds === []) {
            throw new RuntimeException('The project has no ready sources to export.');
        }
        $in = implode(',', $sourceIds);
        $themes = $this->db->fetchAllAssociative(
            'SELECT * FROM themes WHERE project_id = ? AND run_no = (SELECT MAX(run_no) FROM themes WHERE project_id = ?) ORDER BY id',
            [$pid, $pid],
        );
        $themeIn = $themes === [] ? '0' : implode(',', array_map(static fn (array $row): int => (int) $row['id'], $themes));
        $syntheses = $this->db->fetchAllAssociative('SELECT * FROM syntheses WHERE project_id = ? ORDER BY version DESC LIMIT 1', [$pid]);
        $synthesisIn = $syntheses === [] ? '0' : (string) (int) $syntheses[0]['id'];
        $items = $this->db->fetchAllAssociative('SELECT * FROM synthesis_items WHERE synthesis_id IN (' . $synthesisIn . ') ORDER BY ordinal, id');
        $itemIn = $items === [] ? '0' : implode(',', array_map(static fn (array $row): int => (int) $row['id'], $items));
        $chunks = $this->db->fetchAllAssociative('SELECT * FROM source_chunks WHERE source_id IN (' . $in . ') ORDER BY id');
        foreach ($chunks as $index => $chunk) {
            $chunks[$index]['embedding'] = $chunk['embedding'] === null ? null : base64_encode((string) $chunk['embedding']);
        }
        $disciplines = $this->db->fetchFirstColumn(
            'SELECT d.name FROM project_disciplines pd JOIN disciplines d ON d.id = pd.discipline_id WHERE pd.project_id = ? ORDER BY pd.ordinal',
            [$pid],
        );

        return [
            'format' => self::FORMAT,
            'exported_at' => $this->clock->now()->format(DATE_ATOM),
            'project' => [
                'title' => $project['title'],
                'research_question' => $project['research_question'],
                'language' => $project['language'],
                'disciplines' => array_map('strval', $disciplines),
            ],
            'sources' => $sources,
            'source_chunks' => $chunks,
            'source_sections' => $this->db->fetchAllAssociative('SELECT * FROM source_sections WHERE source_id IN (' . $in . ') ORDER BY id'),
            'source_references' => $this->db->fetchAllAssociative('SELECT * FROM source_references WHERE source_id IN (' . $in . ') ORDER BY id'),
            'source_methods' => $this->db->fetchAllAssociative('SELECT * FROM source_methods WHERE source_id IN (' . $in . ')'),
            'findings' => $this->db->fetchAllAssociative('SELECT * FROM findings WHERE source_id IN (' . $in . ') ORDER BY id'),
            'themes' => $themes,
            'theme_sources' => $this->db->fetchAllAssociative('SELECT * FROM theme_sources WHERE theme_id IN (' . $themeIn . ') AND source_id IN (' . $in . ')'),
            'syntheses' => $syntheses,
            'synthesis_items' => $items,
            'interpretation_support' => $this->db->fetchAllAssociative('SELECT * FROM interpretation_support WHERE synthesis_item_id IN (' . $itemIn . ')'),
            'citation_edges' => $this->db->fetchAllAssociative('SELECT * FROM citation_edges WHERE project_id = ? ORDER BY id', [$pid]),
            'suggestions' => $this->discovery->suggestions($pid)['queries'],
            'betweenness' => $this->discovery->cached('citations:' . $pid)['betweenness'] ?? [],
        ];
    }

    /**
     * Copies the fixture into a new project owned by $owner.
     *
     * @param array<string, mixed> $fixture
     * @return string the new project's UUID
     */
    public function import(User $owner, array $fixture): string
    {
        if (($fixture['format'] ?? null) !== self::FORMAT || !is_array($fixture['project'] ?? null)) {
            throw new RuntimeException('Unsupported demo fixture.');
        }
        $meta = $fixture['project'];
        $project = $this->projects->create($owner->id, [
            'title' => (string) $meta['title'],
            'research_question' => is_string($meta['research_question'] ?? null) ? $meta['research_question'] : null,
            'language' => is_string($meta['language'] ?? null) ? $meta['language'] : 'en',
            'disciplines' => is_array($meta['disciplines'] ?? null) ? array_values(array_filter($meta['disciplines'], 'is_string')) : [],
        ]);
        $pid = $project->id;

        $this->db->transactional(function (Connection $db) use ($fixture, $owner, $pid): void {
            $map = ['sources' => [], 'chunks' => [], 'findings' => [], 'themes' => [], 'syntheses' => [], 'items' => []];
            foreach (self::rows($fixture, 'sources') as $row) {
                $values = array_intersect_key($row, array_flip(self::SOURCE_COLUMNS));
                $db->insert('sources', $values + ['uuid' => Uuid::uuid4()->toString(), 'project_id' => $pid, 'added_by' => $owner->id]);
                $map['sources'][(int) $row['id']] = (int) $db->lastInsertId();
            }
            $source = static fn (mixed $id): ?int => $id === null ? null : ($map['sources'][(int) $id] ?? null);

            foreach (self::rows($fixture, 'source_chunks') as $row) {
                $db->insert('source_chunks', [
                    'source_id' => $source($row['source_id']),
                    'project_id' => $pid,
                    'section_kind' => $row['section_kind'],
                    'page' => $row['page'],
                    'ordinal' => $row['ordinal'],
                    'text' => $row['text'],
                    'embedding' => is_string($row['embedding']) ? base64_decode($row['embedding'], true) : null,
                ]);
                $map['chunks'][(int) $row['id']] = (int) $db->lastInsertId();
            }
            foreach (self::rows($fixture, 'source_sections') as $row) {
                $db->insert('source_sections', ['source_id' => $source($row['source_id'])] + self::without($row, ['id', 'source_id']));
            }
            foreach (self::rows($fixture, 'source_references') as $row) {
                $db->insert('source_references', [
                    'source_id' => $source($row['source_id']),
                    'matched_source_id' => $source($row['matched_source_id']),
                ] + self::without($row, ['id', 'source_id', 'matched_source_id']));
            }
            foreach (self::rows($fixture, 'source_methods') as $row) {
                $db->insert('source_methods', ['source_id' => $source($row['source_id'])] + self::without($row, ['source_id']));
            }
            foreach (self::rows($fixture, 'findings') as $row) {
                $db->insert('findings', [
                    'project_id' => $pid,
                    'source_id' => $source($row['source_id']),
                    'chunk_id' => $row['chunk_id'] === null ? null : ($map['chunks'][(int) $row['chunk_id']] ?? null),
                    'job_id' => null,
                ] + self::without($row, ['id', 'project_id', 'source_id', 'chunk_id', 'job_id']));
                $map['findings'][(int) $row['id']] = (int) $db->lastInsertId();
            }
            foreach (self::rows($fixture, 'themes') as $row) {
                $db->insert('themes', ['uuid' => Uuid::uuid4()->toString(), 'project_id' => $pid, 'run_no' => 1] + self::without($row, ['id', 'uuid', 'project_id', 'run_no']));
                $map['themes'][(int) $row['id']] = (int) $db->lastInsertId();
            }
            foreach (self::rows($fixture, 'theme_sources') as $row) {
                $db->insert('theme_sources', [
                    'theme_id' => $map['themes'][(int) $row['theme_id']] ?? null,
                    'source_id' => $source($row['source_id']),
                    'score' => $row['score'],
                ]);
            }
            foreach (self::rows($fixture, 'syntheses') as $row) {
                $db->insert('syntheses', [
                    'uuid' => Uuid::uuid4()->toString(),
                    'project_id' => $pid,
                    'version' => 1,
                    'is_public' => 0,
                    'public_slug' => null,
                    'published_at' => null,
                ] + self::without($row, ['id', 'uuid', 'project_id', 'version', 'is_public', 'public_slug', 'published_at']));
                $map['syntheses'][(int) $row['id']] = (int) $db->lastInsertId();
            }
            foreach (self::rows($fixture, 'synthesis_items') as $row) {
                $db->insert('synthesis_items', [
                    'synthesis_id' => $map['syntheses'][(int) $row['synthesis_id']] ?? null,
                    'theme_id' => $row['theme_id'] === null ? null : ($map['themes'][(int) $row['theme_id']] ?? null),
                    'finding_id' => $row['finding_id'] === null ? null : ($map['findings'][(int) $row['finding_id']] ?? null),
                ] + self::without($row, ['id', 'synthesis_id', 'theme_id', 'finding_id']));
                $map['items'][(int) $row['id']] = (int) $db->lastInsertId();
            }
            foreach (self::rows($fixture, 'interpretation_support') as $row) {
                $item = $map['items'][(int) $row['synthesis_item_id']] ?? null;
                $finding = $map['findings'][(int) $row['finding_id']] ?? null;
                if ($item !== null && $finding !== null) {
                    $db->insert('interpretation_support', ['synthesis_item_id' => $item, 'finding_id' => $finding]);
                }
            }
            foreach (self::rows($fixture, 'citation_edges') as $row) {
                $from = $source($row['citing_source_id']);
                $to = $source($row['cited_source_id']);
                if ($from !== null && $to !== null) {
                    $db->insert('citation_edges', [
                        'project_id' => $pid,
                        'citing_source_id' => $from,
                        'cited_source_id' => $to,
                        'match_method' => $row['match_method'],
                        'confidence' => $row['confidence'],
                    ]);
                }
            }

            $betweenness = [];
            foreach (is_array($fixture['betweenness'] ?? null) ? $fixture['betweenness'] : [] as $oldId => $score) {
                $newId = $source($oldId);
                if ($newId !== null && (is_int($score) || is_float($score))) {
                    $betweenness[(string) $newId] = (float) $score;
                }
            }
            $this->discovery->cache('citations:' . $pid, 'citation_analysis', ['betweenness' => $betweenness], 52 * DiscoveryRepository::WEEK);
            $suggestions = array_values(array_filter(is_array($fixture['suggestions'] ?? null) ? $fixture['suggestions'] : [], 'is_string'));
            if ($suggestions !== []) {
                $this->discovery->saveSuggestions($pid, array_map(static fn (string $text): array => ['text' => $text, 'rationale' => ''], $suggestions));
            }

            // Finished job records, so the screens show when each result was made
            // and the citation map doesn't rerun for unchanged sources.
            $now = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.v');
            $jobs = ['cluster_project' => [], 'compare_methods' => [], 'synthesize' => [], 'citation_analysis' => ['_fingerprint' => $this->discovery->citationFingerprint($pid)]];
            foreach ($jobs as $type => $payload) {
                $db->insert('ai_jobs', [
                    'uuid' => Uuid::uuid4()->toString(),
                    'user_id' => $owner->id,
                    'project_id' => $pid,
                    'source_id' => null,
                    'type' => $type,
                    'status' => 'succeeded',
                    'attempts' => 1,
                    'progress' => 100,
                    'payload' => json_encode($payload === [] ? new \stdClass() : $payload, JSON_THROW_ON_ERROR),
                    'started_at' => $now,
                    'finished_at' => $now,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        });

        return $project->uuid;
    }

    /** @return array<string, mixed> */
    public static function readFixture(string $path = self::FIXTURE): array
    {
        $raw = is_file($path) ? file_get_contents($path) : false;
        $data = is_string($raw) ? json_decode($raw, true) : null;

        return is_array($data) ? $data : throw new RuntimeException('The demo fixture is missing or invalid: ' . basename($path));
    }

    /**
     * @param array<string, mixed> $fixture
     * @return list<array<string, mixed>>
     */
    private static function rows(array $fixture, string $table): array
    {
        $rows = $fixture[$table] ?? [];

        return is_array($rows) ? array_values(array_filter($rows, 'is_array')) : [];
    }

    /**
     * @param array<string, mixed> $row
     * @param list<string> $keys
     * @return array<string, mixed>
     */
    private static function without(array $row, array $keys): array
    {
        return array_diff_key($row, array_flip($keys));
    }
}
