<?php

declare(strict_types=1);

namespace App\Research;

use App\Ai\AiJobRepository;
use App\Ai\AiServiceClient;
use App\Ai\Job;
use App\Ai\JobService;
use App\Projects\Project;
use App\Projects\QuotaService;
use App\Projects\Sharing\SharingLinks;
use App\Shared\Exception\NotFoundException;
use App\Shared\Exception\ValidationException;
use App\Users\User;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Search, themes, methods and syntheses (spec 6.3, F08-F11). Callers have
 * already checked ProjectPolicy; everything here is scoped to that project.
 */
final class ResearchService
{
    private const RRF_K = 60;
    private const SNIPPET = 600;
    /** Background sections are left out of a synthesis when a source has results (ai-service.md §7 q12). */
    private const RESULT_SECTIONS = ['results', 'discussion', 'conclusion', 'abstract'];
    private const BACKGROUND_SECTIONS = ['introduction', 'literature', 'references', 'other'];

    public function __construct(
        private readonly ResearchRepository $research,
        private readonly AiServiceClient $ai,
        private readonly JobService $jobService,
        private readonly AiJobRepository $jobs,
        private readonly QuotaService $quotas,
        private readonly LoggerInterface $logger,
        private readonly SharingLinks $links,
    ) {
    }

    // ------------------------------------------------------------------ search

    /** @return list<array<string, mixed>> the `SearchResult` list, best first */
    public function search(Project $project, string $query): array
    {
        $chunks = [];
        foreach ($this->research->readyChunks($project->id) as $chunk) {
            $chunks[$chunk['id']] = $chunk;
        }
        if ($chunks === []) {
            return [];
        }

        $semantic = [];
        $embedFailed = false;
        try {
            $vector = $this->ai->embed([$query])[0] ?? null;
            if (is_array($vector)) {
                $scores = [];
                foreach ($chunks as $id => $chunk) {
                    if ($chunk['vector'] !== null) {
                        $scores[$id] = Vectors::cosine($vector, $chunk['vector']);
                    }
                }
                arsort($scores);
                $semantic = array_slice(array_keys($scores), 0, 50);
            }
        } catch (Throwable $exception) {
            // The AI host may be asleep: keyword results still answer the question.
            $embedFailed = true;
            $this->logger->warning('Search embedding failed; using keywords only.', ['exception' => $exception::class]);
        }

        try {
            $keyword = $this->research->keywordChunkIds($project->id, $query);
        } catch (Throwable) {
            $keyword = [];
        }
        if ($semantic === [] && $keyword === [] && $embedFailed) {
            throw ResearchException::aiUnavailable();
        }

        // Reciprocal rank fusion (k = 60) of both lists (spec 7, semantic search).
        $fused = [];
        foreach ([$semantic, $keyword] as $list) {
            foreach ($list as $rank => $id) {
                if (isset($chunks[$id])) {
                    $fused[$id] = ($fused[$id] ?? 0.0) + 1.0 / (self::RRF_K + $rank + 1);
                }
            }
        }
        arsort($fused);
        $top = array_slice($fused, 0, 10, true);
        if ($top === []) {
            return [];
        }
        $best = max($top);
        $refs = $this->research->sourceRefs(array_map(static fn (int $id): int => $chunks[$id]['source_id'], array_keys($top)));
        $terms = self::terms($query);

        $results = [];
        foreach ($top as $id => $score) {
            $chunk = $chunks[$id];
            [$snippet, $highlights] = self::snippet($chunk['text'], $terms);
            $results[] = [
                'source' => $refs[$chunk['source_id']] ?? null,
                'page' => $chunk['page'],
                'section_kind' => $chunk['section_kind'],
                'text' => $snippet,
                'highlights' => $highlights,
                'score' => round($best > 0 ? $score / $best : 0.0, 4),
            ];
        }

        return array_values(array_filter($results, static fn (array $result): bool => $result['source'] !== null));
    }

    // ------------------------------------------------------------------ themes

    /** @return array<string, mixed> the `ThemeRun` shape */
    public function themes(Project $project): array
    {
        $themes = $this->research->latestThemes($project->id);
        $memberIds = [];
        foreach ($themes as $theme) {
            foreach ($theme['sources'] as $member) {
                $memberIds[] = $member['source_id'];
            }
        }
        $unclustered = array_values(array_diff($this->research->readySourceIds($project->id), $memberIds));
        $refs = $this->research->sourceRefs(array_merge($memberIds, $unclustered));
        $latest = $this->jobs->latestForProject($project->id, 'cluster_project');

        $presented = [];
        foreach ($themes as $theme) {
            $top = array_slice(array_map(static fn (array $member): int => $member['source_id'], $theme['sources']), 0, 2);
            $presented[] = [
                'id' => $theme['uuid'],
                'name' => $theme['name'],
                'description' => $theme['description'],
                'user_renamed' => $theme['user_renamed'],
                'sources' => array_values(array_filter(array_map(
                    static fn (array $member): ?array => isset($refs[$member['source_id']])
                        ? ['source' => $refs[$member['source_id']], 'score' => round($member['score'], 4)]
                        : null,
                    $theme['sources'],
                ))),
                'quotes' => array_slice($this->presentFindings($this->research->findingsOf($top)), 0, 2),
            ];
        }

        return [
            'run_no' => $this->research->latestRunNo($project->id),
            'generated_at' => $latest !== null && $latest->status === 'succeeded' ? $latest->finishedAt?->format(DATE_ATOM) : null,
            'themes' => $presented,
            'unclustered' => array_values(array_filter(array_map(static fn (int $id): ?array => $refs[$id] ?? null, $unclustered))),
            'job' => self::running($latest),
        ];
    }

    public function runThemes(User $user, Project $project): Job
    {
        $this->assertIdle($project, 'cluster_project');
        $bySource = [];
        foreach ($this->research->readyChunks($project->id) as $chunk) {
            if ($chunk['vector'] !== null) {
                $bySource[$chunk['source_id']][] = $chunk;
            }
        }
        $sources = [];
        foreach ($bySource as $sourceId => $chunks) {
            $mean = Vectors::mean(array_map(static fn (array $chunk): array => $chunk['vector'], $chunks));
            if ($mean === null) {
                continue;
            }
            usort($chunks, static fn (array $a, array $b): int => Vectors::cosine($mean, $b['vector']) <=> Vectors::cosine($mean, $a['vector']));
            $sources[] = [
                'source_id' => $sourceId,
                'vector' => $mean,
                'samples' => array_map(
                    static fn (array $chunk): array => ['chunk_id' => $chunk['id'], 'text' => mb_substr($chunk['text'], 0, 4000)],
                    array_slice($chunks, 0, 5),
                ),
            ];
        }
        if (count($sources) < 2) {
            throw ResearchException::notEnoughSources();
        }

        return $this->startAiRequest($user, $project, 'cluster_project', [
            'language' => $project->language,
            'sources' => array_slice($sources, 0, 30),
        ]);
    }

    /**
     * Rename (`name`, `description`) or merge (`merge_with`) one theme of the latest run.
     *
     * @return array<string, mixed> the updated `ThemeRun`
     */
    public function updateTheme(Project $project, string $themeUuid, ?string $name, ?string $description, bool $hasDescription, ?string $mergeWith): array
    {
        $theme = $this->research->themeByUuid($project->id, $themeUuid) ?? throw new NotFoundException();
        if ($mergeWith !== null) {
            $other = $this->research->themeByUuid($project->id, $mergeWith) ?? throw new NotFoundException();
            if ($other['id'] === $theme['id']) {
                throw new ValidationException(['merge_with' => 'research.validation.merge_self']);
            }
            $this->research->mergeThemes($theme['id'], $other['id']);
        }
        $values = [];
        if ($name !== null) {
            $values['name'] = $name;
            $values['user_renamed'] = 1;
        }
        if ($hasDescription) {
            $values['description'] = $description;
        }
        if ($values !== []) {
            $this->research->updateTheme($theme['id'], $values);
        }

        return $this->themes($project);
    }

    // ----------------------------------------------------------------- methods

    /** @return array{rows: list<array<string, mixed>>, job: array<string, mixed>|null} */
    public function methods(User $user, Project $project, bool $canEdit): array
    {
        $latest = $this->jobs->latestForProject($project->id, 'compare_methods');
        $job = self::running($latest);
        $failed = $this->research->sourcesNeedingMethods($project->id);
        // Opening the table retries sources whose extraction lost every LLM (no quota: it isn't a new request).
        if ($job === null && $failed !== [] && $canEdit && ($latest === null || $latest->status !== 'failed')) {
            $sources = [];
            foreach ($failed as $sourceId) {
                $chunks = $this->research->methodChunks($sourceId);
                if ($chunks !== []) {
                    $sources[] = ['source_id' => $sourceId, 'chunks' => $chunks];
                }
            }
            if ($sources !== []) {
                $created = $this->jobService->create($user, $project, null, 'compare_methods', ['language' => $project->language, 'sources' => $sources]);
                $job = self::running($this->jobService->submit($created));
            }
        }

        $rows = $this->research->methodsTable($project->id);
        $refs = $this->research->sourceRefs(array_map(static fn (array $row): int => $row['source_id'], $rows));
        $presented = [];
        foreach ($rows as $row) {
            $methods = $row['methods'];
            $evidence = $row['evidence'];
            $cell = static function (string $field, ?string $value) use ($evidence): ?array {
                $proof = $evidence[$field] ?? null;
                if ($proof !== null) {
                    return ['value' => $value ?? $proof['text'], 'quote' => $proof['quote'], 'page' => $proof['page']];
                }

                return $value === null || $value === '' ? null : ['value' => $value, 'quote' => null, 'page' => null];
            };
            $countries = is_array($methods) && is_string($methods['countries'] ?? null) ? json_decode($methods['countries'], true) : null;
            $start = is_array($methods) ? ($methods['period_start'] ?? null) : null;
            $end = is_array($methods) ? ($methods['period_end'] ?? null) : null;
            $period = $start !== null || $end !== null
                ? ($start !== null && $end !== null && $start !== $end ? $start . '–' . $end : (string) ($start ?? $end))
                : null;
            $status = $row['methods_status'] ?? ($methods === null ? 'not_found' : 'ok');
            $presented[] = [
                'source' => $refs[$row['source_id']] ?? null,
                'status' => $status === 'failed' && $job !== null ? 'pending' : $status,
                'design' => $cell('design', self::str($methods['design'] ?? null)),
                'sample_size' => $cell('sample_size', self::str($methods['sample_size'] ?? null)),
                'countries' => $cell('countries', is_array($countries) && $countries !== [] ? implode(', ', array_filter($countries, 'is_string')) : null),
                'period' => $cell('period_start', $period),
                'data_collection' => $cell('data_collection', self::str($methods['data_collection'] ?? null)),
                'analysis' => $cell('analysis', self::str($methods['analysis'] ?? null)),
                'population' => $cell('population', self::str($methods['population'] ?? null)),
                'key_finding' => $row['key_finding'] === null ? null : [
                    'value' => $row['key_finding']['text'],
                    'quote' => $row['key_finding']['quote'],
                    'page' => $row['key_finding']['page'],
                ],
            ];
        }

        return ['rows' => array_values(array_filter($presented, static fn (array $row): bool => $row['source'] !== null)), 'job' => $job];
    }

    // --------------------------------------------------------------- syntheses

    /** @return array{versions: list<array<string, mixed>>, job: array<string, mixed>|null} */
    public function syntheses(Project $project): array
    {
        return [
            'versions' => array_map([self::class, 'presentSummary'], $this->research->syntheses($project->id)),
            'job' => self::running($this->jobs->latestForProject($project->id, 'synthesize')),
        ];
    }

    public function generateSynthesis(User $user, Project $project): Job
    {
        $this->assertIdle($project, 'synthesize');
        $themes = array_slice($this->research->latestThemes($project->id), 0, 6);
        if ($themes === []) {
            throw ResearchException::themesRequired();
        }
        $bySource = [];
        foreach ($this->research->readyChunks($project->id) as $chunk) {
            if ($chunk['vector'] !== null) {
                $bySource[$chunk['source_id']][] = $chunk;
            }
        }
        $refs = $this->research->sourceRefs(array_keys($bySource));

        $payloadThemes = [];
        foreach ($themes as $theme) {
            $members = array_values(array_filter(array_map(static fn (array $m): int => $m['source_id'], $theme['sources']), static fn (int $id): bool => isset($bySource[$id])));
            $centroid = Vectors::mean(array_values(array_filter(array_map(
                static fn (int $id): ?array => Vectors::mean(array_map(static fn (array $chunk): array => $chunk['vector'], $bySource[$id])),
                $members,
            ))));
            if ($centroid === null) {
                continue;
            }
            $candidates = [];
            foreach ($members as $sourceId) {
                $chunks = $bySource[$sourceId];
                $hasResults = array_filter($chunks, static fn (array $chunk): bool => in_array($chunk['section_kind'], self::RESULT_SECTIONS, true)) !== [];
                $scored = [];
                foreach ($chunks as $chunk) {
                    if ($hasResults && in_array($chunk['section_kind'], self::BACKGROUND_SECTIONS, true)) {
                        continue;
                    }
                    $scored[] = ['chunk' => $chunk, 'score' => Vectors::cosine($centroid, $chunk['vector'])];
                }
                usort($scored, static fn (array $a, array $b): int => $b['score'] <=> $a['score']);
                array_push($candidates, ...array_slice($scored, 0, 4)); // at most 4 passages per source
            }
            usort($candidates, static fn (array $a, array $b): int => $b['score'] <=> $a['score']);
            $chunks = array_map(static fn (array $entry): array => [
                'chunk_id' => $entry['chunk']['id'],
                'source_id' => $entry['chunk']['source_id'],
                'source_type' => $refs[$entry['chunk']['source_id']]['work_type'] ?? 'other',
                'text' => mb_substr($entry['chunk']['text'], 0, 20000),
            ], array_slice($candidates, 0, 12));
            if ($chunks !== []) {
                $payloadThemes[] = [
                    'theme_id' => $theme['id'],
                    'name' => $theme['name'],
                    'description' => $theme['description'] ?? '',
                    'chunks' => $chunks,
                ];
            }
        }
        if ($payloadThemes === []) {
            throw ResearchException::themesRequired();
        }

        return $this->startAiRequest($user, $project, 'synthesize', [
            'language' => $project->language,
            'research_question' => mb_substr($project->researchQuestion ?? '', 0, 1000),
            'themes' => $payloadThemes,
        ]);
    }

    /** @return array<string, mixed> the `Synthesis` shape */
    public function synthesis(Project $project, string $uuid): array
    {
        $summary = $this->research->synthesisByUuid($project->id, $uuid) ?? throw new NotFoundException();
        $rows = $this->research->synthesisItems($summary['id']);
        $support = $this->research->supportOf($summary['id']);
        $refs = $this->research->sourceRefs(array_values(array_filter(array_map(static fn (array $row): ?int => $row['source_id'] === null ? null : (int) $row['source_id'], $rows))));

        $findingKeys = [];
        foreach ($rows as $key => $row) {
            if ($row['kind'] === 'finding' && $row['finding_id'] !== null) {
                $findingKeys[(int) $row['finding_id']] = $key;
            }
        }
        $items = [];
        foreach ($rows as $key => $row) {
            $item = [
                'key' => $key,
                'kind' => (string) $row['kind'],
                'theme_id' => $row['theme_uuid'] === null ? null : (string) $row['theme_uuid'],
                'text' => (string) $row['text'],
                'finding' => null,
            ];
            if ($row['kind'] === 'finding') {
                $source = $row['source_id'] === null ? null : ($refs[(int) $row['source_id']] ?? null);
                if ($source === null || $row['quote'] === null) {
                    continue; // the source was deleted: its finding goes with it
                }
                $item['finding'] = [
                    'text' => (string) $row['finding_text'],
                    'quote' => (string) $row['quote'],
                    'page' => $row['page'] === null ? null : (int) $row['page'],
                    'section_kind' => $row['section_kind'] === null ? null : (string) $row['section_kind'],
                    'needs_review' => (bool) $row['needs_review'],
                    'source' => $source,
                ];
            }
            if ($row['kind'] === 'interpretation') {
                $keys = [];
                foreach ($support[(int) $row['id']] ?? [] as $findingId) {
                    if (isset($findingKeys[$findingId])) {
                        $keys[] = $findingKeys[$findingId];
                    }
                }
                if ($keys === []) {
                    continue; // its findings are gone: never show an unsupported interpretation
                }
                $item['supported_by'] = $keys;
            }
            $items[] = $item;
        }

        $publicUrl = $summary['is_public'] && $summary['public_slug'] !== null
            ? $this->links->publicSynthesis($summary['language'], $summary['public_slug'])
            : null;

        return self::presentSummary($summary) + ['public_url' => $publicUrl, 'items' => $items];
    }

    /**
     * Applies edit / add_note / remove in order, on the items as listed by GET.
     *
     * @param list<array<string, mixed>> $operations
     * @return array<string, mixed>
     */
    public function updateSynthesis(Project $project, string $uuid, array $operations): array
    {
        $summary = $this->research->synthesisByUuid($project->id, $uuid) ?? throw new NotFoundException();
        $items = array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'kind' => (string) $row['kind'],
            'text' => (string) $row['text'],
            'theme_id' => null,
            'finding_id' => $row['finding_id'] === null ? null : (int) $row['finding_id'],
        ], $this->research->synthesisItems($summary['id']));

        foreach ($operations as $index => $operation) {
            $op = $operation['op'] ?? null;
            $text = is_string($operation['text'] ?? null) ? trim($operation['text']) : null;
            $key = $operation['key'] ?? $operation['after_key'] ?? null;
            $invalid = static fn (): ValidationException => new ValidationException(["operations.{$index}" => 'validation.invalid']);
            if ($op === 'edit') {
                if (!is_int($key) || !isset($items[$key]) || !in_array($items[$key]['kind'], ['heading', 'user_text'], true) || $text === null || $text === '' || mb_strlen($text) > 5000) {
                    throw $invalid();
                }
                $items[$key]['text'] = $text;
            } elseif ($op === 'add_note') {
                $after = $operation['after_key'] ?? null;
                if (($after !== null && (!is_int($after) || !isset($items[$after]))) || $text === null || $text === '' || mb_strlen($text) > 5000) {
                    throw $invalid();
                }
                $note = ['id' => null, 'kind' => 'user_text', 'text' => $text, 'theme_id' => null, 'finding_id' => null];
                $position = $after === null ? 0 : $after + 1;
                array_splice($items, $position, 0, [$note]);
            } elseif ($op === 'remove') {
                if (!is_int($key) || !isset($items[$key]) || $items[$key]['kind'] !== 'user_text') {
                    throw $invalid();
                }
                array_splice($items, $key, 1);
            } else {
                throw $invalid();
            }
        }
        $this->research->saveSynthesisOrder($summary['id'], $items);

        return $this->synthesis($project, $uuid);
    }

    // ----------------------------------------------------------------- helpers

    /** @param array<string, mixed> $payload */
    private function startAiRequest(User $user, Project $project, string $type, array $payload): Job
    {
        $this->quotas->assert($user, 'ai_requests');
        $job = $this->jobService->submit($this->jobService->create($user, $project, null, $type, $payload));
        if ($job->status !== 'failed') {
            $this->quotas->increment($user, 'ai_requests');
        }

        return $job;
    }

    private function assertIdle(Project $project, string $type): void
    {
        if (self::running($this->jobs->latestForProject($project->id, $type)) !== null) {
            throw ResearchException::jobRunning();
        }
    }

    /** @return array<string, mixed>|null the job while it is queued or running */
    private static function running(?Job $job): ?array
    {
        return $job !== null && in_array($job->status, ['queued', 'running'], true) ? $job->toArray() : null;
    }

    /**
     * @param list<array<string, mixed>> $rows findings rows from ResearchRepository::findingsOf()
     * @return list<array<string, mixed>>
     */
    private function presentFindings(array $rows): array
    {
        $refs = $this->research->sourceRefs(array_map(static fn (array $row): int => (int) $row['source_id'], $rows));
        $findings = [];
        foreach ($rows as $row) {
            $source = $refs[(int) $row['source_id']] ?? null;
            if ($source !== null) {
                $findings[] = [
                    'text' => (string) $row['text'],
                    'quote' => (string) $row['quote'],
                    'page' => $row['page'] === null ? null : (int) $row['page'],
                    'section_kind' => $row['section_kind'] === null ? null : (string) $row['section_kind'],
                    'needs_review' => (bool) $row['needs_review'],
                    'source' => $source,
                ];
            }
        }

        return $findings;
    }

    /**
     * @param array{uuid: string, version: int, language: string, created_at: string, dropped_count: int, is_public: bool} $summary
     * @return array<string, mixed>
     */
    private static function presentSummary(array $summary): array
    {
        return [
            'id' => $summary['uuid'],
            'version' => $summary['version'],
            'language' => $summary['language'],
            'created_at' => (new \DateTimeImmutable($summary['created_at'], new \DateTimeZone('UTC')))->format(DATE_ATOM),
            'dropped_count' => $summary['dropped_count'],
            'is_public' => $summary['is_public'],
        ];
    }

    /** @return list<string> lowercase words of 3+ letters, to highlight */
    private static function terms(string $query): array
    {
        $words = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($query)) ?: [];

        return array_values(array_unique(array_filter($words, static fn (string $word): bool => mb_strlen($word) >= 3)));
    }

    /**
     * A window of about 600 characters around the first matching term, and the
     * [start, end) ranges of every term in it (plain text, never HTML).
     *
     * @param list<string> $terms
     * @return array{0: string, 1: list<array{0: int, 1: int}>}
     */
    private static function snippet(string $text, array $terms): array
    {
        $text = (string) preg_replace('/\s+/u', ' ', trim($text));
        $lower = mb_strtolower($text);
        $first = null;
        foreach ($terms as $term) {
            $at = mb_strpos($lower, $term);
            if ($at !== false && ($first === null || $at < $first)) {
                $first = $at;
            }
        }
        $length = mb_strlen($text);
        $start = $first === null ? 0 : max(0, min($first - 150, $length - self::SNIPPET));
        $snippet = mb_substr($text, $start, self::SNIPPET);
        $prefix = $start > 0 ? '…' : '';
        $suffix = $start + self::SNIPPET < $length ? '…' : '';
        $snippet = $prefix . $snippet . $suffix;

        $ranges = [];
        $haystack = mb_strtolower($snippet);
        foreach ($terms as $term) {
            $offset = 0;
            while (($at = mb_strpos($haystack, $term, $offset)) !== false) {
                $ranges[] = [$at, $at + mb_strlen($term)];
                $offset = $at + mb_strlen($term);
            }
        }
        usort($ranges, static fn (array $a, array $b): int => $a[0] <=> $b[0]);

        return [$snippet, $ranges];
    }

    private static function str(mixed $value): ?string
    {
        return is_scalar($value) && (string) $value !== '' ? (string) $value : null;
    }
}
