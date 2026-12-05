<?php

declare(strict_types=1);

namespace App\Research;

use App\Ai\Job;
use App\Ai\JobResultRepository;
use App\Shared\Clock\Clock;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use RuntimeException;

/**
 * Saves the results of the project-level AI jobs (docs/api/ai-service.md
 * §6.2-6.4). The AI's output is untrusted: every id must be one PHP sent,
 * every quote is checked again against its stored passage, and an
 * interpretation survives only with at least one valid finding (spec 6.4).
 *
 * Each save locks the job row first and does nothing if the job is already
 * finished, so two polls arriving together never save a result twice.
 */
final class ResearchResultRepository
{
    private const METHOD_FIELDS = ['design', 'sample_size', 'countries', 'period_start', 'period_end', 'data_collection', 'analysis', 'population'];

    public function __construct(
        private readonly Connection $db,
        private readonly Clock $clock,
    ) {
    }

    /** @param array<string, mixed> $result cluster_project result */
    public function applyThemes(Job $job, array $result): void
    {
        $projectId = $job->projectId ?? throw new RuntimeException('A clustering job must belong to a project.');
        $sent = self::sentSourceIds($job->payload);
        $themes = self::list($result['themes'] ?? null);

        $this->inJobTransaction($job, function () use ($projectId, $sent, $themes): void {
            $run = (int) $this->db->fetchOne('SELECT COALESCE(MAX(run_no), 0) FROM themes WHERE project_id = ?', [$projectId]) + 1;
            foreach ($themes as $theme) {
                $name = self::text($theme['name'] ?? null, 200);
                $ids = is_array($theme['source_ids'] ?? null) ? array_values($theme['source_ids']) : [];
                $scores = is_array($theme['scores'] ?? null) ? array_values($theme['scores']) : [];
                $members = [];
                foreach ($ids as $index => $id) {
                    if (is_int($id) && isset($sent[$id])) {
                        $score = $scores[$index] ?? null;
                        $members[$id] = is_int($score) || is_float($score) ? max(0.0, min(1.0, (float) $score)) : null;
                    }
                }
                if ($name === null || $members === []) {
                    continue;
                }
                $this->db->insert('themes', [
                    'uuid' => Uuid::uuid4()->toString(),
                    'project_id' => $projectId,
                    'name' => $name,
                    'description' => self::text($theme['description'] ?? null, 500),
                    'run_no' => $run,
                    'user_renamed' => 0,
                ]);
                $themeId = (int) $this->db->lastInsertId();
                foreach ($members as $sourceId => $score) {
                    $this->db->insert('theme_sources', ['theme_id' => $themeId, 'source_id' => $sourceId, 'score' => $score]);
                }
            }
        });
    }

    /** @param array<string, mixed> $result compare_methods result */
    public function applyMethods(Job $job, array $result): void
    {
        $projectId = $job->projectId ?? throw new RuntimeException('A methods job must belong to a project.');
        $sent = self::sentSourceIds($job->payload);

        $this->inJobTransaction($job, function () use ($job, $projectId, $sent, $result): void {
            foreach (self::list($result['sources'] ?? null) as $entry) {
                $sourceId = $entry['source_id'] ?? null;
                if (!is_int($sourceId) || !isset($sent[$sourceId])) {
                    continue;
                }
                $chunks = $this->chunksOf($projectId, $sourceId);
                $this->db->executeStatement(
                    "DELETE FROM findings WHERE source_id = ? AND (kind LIKE 'method\\_%' OR kind = 'key_finding')",
                    [$sourceId],
                );
                $this->db->delete('source_methods', ['source_id' => $sourceId]);

                $methods = is_array($entry['methods'] ?? null) ? $entry['methods'] : null;
                if ($methods !== null) {
                    $countries = is_array($methods['countries'] ?? null) ? array_values(array_filter($methods['countries'], 'is_string')) : [];
                    $this->db->insert('source_methods', [
                        'source_id' => $sourceId,
                        'design' => self::text($methods['design'] ?? null, 80),
                        'sample_size' => is_int($methods['sample_size'] ?? null) && $methods['sample_size'] > 0 ? $methods['sample_size'] : null,
                        'countries' => json_encode($countries, JSON_THROW_ON_ERROR),
                        'period_start' => self::year($methods['period_start'] ?? null),
                        'period_end' => self::year($methods['period_end'] ?? null),
                        'data_collection' => self::text($methods['data_collection'] ?? null, 5000),
                        'analysis' => self::text($methods['analysis'] ?? null, 5000),
                        'population' => self::text($methods['population'] ?? null, 5000),
                    ]);
                    $evidence = is_array($methods['evidence'] ?? null) ? $methods['evidence'] : [];
                    foreach (self::METHOD_FIELDS as $field) {
                        $proof = $evidence[$field] ?? null;
                        $value = $methods[$field] ?? null;
                        if (!is_array($proof) || $value === null || $value === '' || $value === []) {
                            continue;
                        }
                        $text = is_array($value) ? implode(', ', array_filter($value, 'is_string')) : (is_scalar($value) ? (string) $value : '');
                        $this->saveFinding($job, $projectId, $chunks, $proof['chunk_id'] ?? null, $text, $proof['quote'] ?? null, 'method_' . $field);
                    }
                }
                foreach (self::list($entry['findings'] ?? null) as $finding) {
                    $this->saveFinding($job, $projectId, $chunks, $finding['chunk_id'] ?? null, $finding['text'] ?? null, $finding['quote'] ?? null, 'key_finding');
                }
                $status = $entry['methods_status'] ?? ($methods === null ? 'not_found' : 'ok');
                $this->db->update('sources', [
                    'methods_status' => in_array($status, ['ok', 'not_found', 'failed'], true) ? $status : 'not_found',
                ], ['id' => $sourceId]);
            }
        });
    }

    /** @param array<string, mixed> $result synthesize result */
    public function applySynthesis(Job $job, array $result): void
    {
        $projectId = $job->projectId ?? throw new RuntimeException('A synthesis job must belong to a project.');
        $sentThemes = [];
        foreach (self::list($job->payload['themes'] ?? null) as $theme) {
            if (is_int($theme['theme_id'] ?? null)) {
                $chunkIds = array_map(static fn (array $chunk): int => (int) ($chunk['chunk_id'] ?? 0), self::list($theme['chunks'] ?? null));
                $sentThemes[$theme['theme_id']] = ['name' => (string) ($theme['name'] ?? ''), 'chunks' => array_flip($chunkIds)];
            }
        }
        $language = in_array($job->payload['language'] ?? null, ['en', 'fr', 'es'], true) ? $job->payload['language'] : 'en';

        $this->inJobTransaction($job, function () use ($job, $projectId, $sentThemes, $result, $language): void {
            $version = (int) $this->db->fetchOne('SELECT COALESCE(MAX(version), 0) FROM syntheses WHERE project_id = ?', [$projectId]) + 1;
            $this->db->insert('syntheses', [
                'uuid' => Uuid::uuid4()->toString(),
                'project_id' => $projectId,
                'version' => $version,
                'language' => $language,
                'dropped_count' => 0,
                'is_public' => 0,
                'created_at' => $this->now(),
            ]);
            $synthesisId = (int) $this->db->lastInsertId();
            $dropped = is_int($result['dropped_count'] ?? null) ? max(0, $result['dropped_count']) : 0;
            $ordinal = 0;

            foreach (self::list($result['themes'] ?? null) as $theme) {
                $themeId = $theme['theme_id'] ?? null;
                if (!is_int($themeId) || !isset($sentThemes[$themeId])) {
                    continue;
                }
                $allowed = $sentThemes[$themeId]['chunks'];
                $chunks = $this->chunksById($projectId, array_keys($allowed));
                $items = [];
                /** @var array<string, int> $keyToFinding */
                $keyToFinding = [];
                foreach (self::list($theme['findings'] ?? null) as $finding) {
                    $chunkId = $finding['chunk_id'] ?? null;
                    $key = $finding['key'] ?? null;
                    $chunk = is_int($chunkId) && isset($allowed[$chunkId]) ? ($chunks[$chunkId] ?? null) : null;
                    $findingId = $chunk === null ? null : $this->insertFinding($job, $projectId, $chunk, $finding['text'] ?? null, $finding['quote'] ?? null, 'synthesis');
                    if ($findingId === null || !is_string($key)) {
                        ++$dropped;
                        continue;
                    }
                    $keyToFinding[$key] = $findingId;
                    $items[] = ['kind' => 'finding', 'text' => (string) $finding['text'], 'finding_id' => $findingId, 'support' => []];
                }
                foreach (self::list($theme['interpretations'] ?? null) as $interpretation) {
                    $text = self::text($interpretation['text'] ?? null, 5000);
                    $keys = is_array($interpretation['supported_by'] ?? null) ? $interpretation['supported_by'] : [];
                    $support = [];
                    foreach ($keys as $key) {
                        if (!is_string($key) || !isset($keyToFinding[$key])) {
                            $support = [];
                            break;
                        }
                        $support[] = $keyToFinding[$key];
                    }
                    if ($text === null || $support === []) {
                        ++$dropped; // an interpretation with no valid finding is never shown (spec 2)
                        continue;
                    }
                    $items[] = ['kind' => 'interpretation', 'text' => $text, 'finding_id' => null, 'support' => array_values(array_unique($support))];
                }
                if ($items === []) {
                    continue;
                }
                $this->insertItem($synthesisId, $themeId, $ordinal++, 'heading', $sentThemes[$themeId]['name'], null);
                foreach ($items as $item) {
                    $itemId = $this->insertItem($synthesisId, $themeId, $ordinal++, $item['kind'], $item['text'], $item['finding_id']);
                    foreach ($item['support'] as $findingId) {
                        $this->db->insert('interpretation_support', ['synthesis_item_id' => $itemId, 'finding_id' => $findingId]);
                    }
                }
            }
            $this->db->update('syntheses', ['dropped_count' => $dropped], ['id' => $synthesisId]);
        });
    }

    /** @param callable(): void $work */
    private function inJobTransaction(Job $job, callable $work): void
    {
        $this->db->transactional(function () use ($job, $work): void {
            $status = $this->db->fetchOne('SELECT status FROM ai_jobs WHERE id = ? FOR UPDATE', [$job->id]);
            if (!in_array($status, ['queued', 'running'], true)) {
                return; // another poll saved it already
            }
            $work();
        });
    }

    /**
     * @param array<int, array{id: int, source_id: int, page: ?int, text: string}> $chunks
     */
    private function saveFinding(Job $job, int $projectId, array $chunks, mixed $chunkId, mixed $text, mixed $quote, string $kind): void
    {
        if (is_int($chunkId) && isset($chunks[$chunkId])) {
            $this->insertFinding($job, $projectId, $chunks[$chunkId], $text, $quote, $kind);
        }
    }

    /**
     * Inserts a finding only when its quote really is in the passage.
     *
     * @param array{id: int, source_id: int, page: ?int, text: string} $chunk
     */
    private function insertFinding(Job $job, int $projectId, array $chunk, mixed $text, mixed $quote, string $kind): ?int
    {
        $text = self::text($text, 65000);
        $quote = self::text($quote, 65000);
        if ($text === null || $quote === null || !JobResultRepository::quoteMatches($chunk['text'], $quote)) {
            return null;
        }
        $this->db->insert('findings', [
            'project_id' => $projectId,
            'source_id' => $chunk['source_id'],
            'chunk_id' => $chunk['id'],
            'text' => $text,
            'quote' => $quote,
            'page' => $chunk['page'],
            'kind' => $kind,
            'job_id' => $job->id,
        ]);

        return (int) $this->db->lastInsertId();
    }

    private function insertItem(int $synthesisId, int $themeId, int $ordinal, string $kind, string $text, ?int $findingId): int
    {
        $this->db->insert('synthesis_items', [
            'synthesis_id' => $synthesisId,
            'theme_id' => $themeId,
            'ordinal' => $ordinal,
            'kind' => $kind,
            'text' => $text,
            'finding_id' => $findingId,
        ]);

        return (int) $this->db->lastInsertId();
    }

    /** @return array<int, array{id: int, source_id: int, page: ?int, text: string}> */
    private function chunksOf(int $projectId, int $sourceId): array
    {
        return $this->mapChunks($this->db->fetchAllAssociative(
            'SELECT id, source_id, page, text FROM source_chunks WHERE project_id = ? AND source_id = ?',
            [$projectId, $sourceId],
        ));
    }

    /**
     * @param list<int> $ids
     * @return array<int, array{id: int, source_id: int, page: ?int, text: string}>
     */
    private function chunksById(int $projectId, array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return $this->mapChunks($this->db->fetchAllAssociative(
            'SELECT id, source_id, page, text FROM source_chunks WHERE project_id = ? AND id IN (?)',
            [$projectId, $ids],
            [\Doctrine\DBAL\ParameterType::INTEGER, ArrayParameterType::INTEGER],
        ));
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return array<int, array{id: int, source_id: int, page: ?int, text: string}>
     */
    private function mapChunks(array $rows): array
    {
        $chunks = [];
        foreach ($rows as $row) {
            $chunks[(int) $row['id']] = [
                'id' => (int) $row['id'],
                'source_id' => (int) $row['source_id'],
                'page' => $row['page'] === null ? null : (int) $row['page'],
                'text' => (string) $row['text'],
            ];
        }

        return $chunks;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<int, true>
     */
    private static function sentSourceIds(array $payload): array
    {
        $ids = [];
        foreach (self::list($payload['sources'] ?? null) as $source) {
            if (is_int($source['source_id'] ?? null)) {
                $ids[$source['source_id']] = true;
            }
        }

        return $ids;
    }

    /** @return list<array<mixed>> */
    private static function list(mixed $value): array
    {
        return is_array($value) && array_is_list($value) ? array_values(array_filter($value, 'is_array')) : [];
    }

    private static function text(mixed $value, int $max): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $value = trim($value);

        return $value === '' ? null : mb_substr($value, 0, $max);
    }

    private static function year(mixed $value): ?int
    {
        return is_int($value) && $value >= 1000 && $value <= 2100 ? $value : null;
    }

    private function now(): string
    {
        return $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.v');
    }
}
