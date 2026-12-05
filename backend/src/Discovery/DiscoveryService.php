<?php

declare(strict_types=1);

namespace App\Discovery;

use App\Ai\AiJobRepository;
use App\Ai\AiServiceClient;
use App\Ai\Job;
use App\Ai\JobService;
use App\Media\CloudinaryService;
use App\Projects\Project;
use App\Projects\QuotaService;
use App\Research\Vectors;
use App\Shared\Exception\NotFoundException;
use App\Sources\Source;
use App\Sources\SourceRepository;
use App\Users\User;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;
use Throwable;

/**
 * Find sources, suggested searches, citation chasing and the citation map
 * (spec 6.4, F13, F16, F21). Callers have already checked ProjectPolicy.
 */
final class DiscoveryService
{
    private const PER_PAGE = 20;

    public function __construct(
        private readonly PaperDatabase $scholarly,
        private readonly DiscoveryRepository $repository,
        private readonly SourceRepository $sources,
        private readonly AiServiceClient $ai,
        private readonly JobService $jobService,
        private readonly AiJobRepository $jobs,
        private readonly QuotaService $quotas,
        private readonly CloudinaryService $cloudinary,
        private readonly LoggerInterface $logger,
    ) {
    }

    // ------------------------------------------------------------- discover

    /**
     * OpenAlex first; Semantic Scholar fills in abstracts and adds papers
     * OpenAlex lacks (page 1). Ranked by meaning when a project is given.
     *
     * @return array{items: list<array<string, mixed>>, total: int}
     */
    public function search(string $query, ?Project $project, bool $openAccessOnly, int $page): array
    {
        $key = 'discover:' . mb_strtolower(trim($query)) . '|' . ($openAccessOnly ? 1 : 0) . '|' . $page;
        $cached = $this->repository->cached($key);
        if ($cached !== null && is_array($cached['items'] ?? null)) {
            /** @var list<array<string, mixed>> $items */
            $items = $cached['items'];
            $total = (int) ($cached['total'] ?? count($items));
        } else {
            [$items, $total] = $this->fetch($query, $openAccessOnly, $page);
            $this->repository->cache($key, 'discover', ['items' => $items, 'total' => $total]);
        }

        if ($project !== null) {
            $items = $this->rank($this->markInProject($items, $project), $project);
        }

        return ['items' => $items, 'total' => $total];
    }

    /**
     * Adds an OpenAlex work as a `discovered` source. Python fetches its open
     * PDF when there is one, and otherwise keeps the abstract (`abstract_only`).
     *
     * @return array{source: Source, job: Job}
     */
    public function add(User $user, Project $project, string $openAlexId): array
    {
        $work = $this->work($openAlexId) ?? throw new NotFoundException();
        $keys = $this->repository->projectKeys($project->id);
        $doi = Works::doi($work['doi'] ?? null);
        if (isset($keys['openalex'][$openAlexId]) || ($doi !== null && isset($keys['doi'][$doi]))) {
            throw DiscoveryException::duplicate();
        }
        $this->quotas->assert($user, 'source', $project);

        $uuid = Uuid::uuid4()->toString();
        $source = $this->sources->createPending($user, $project, $uuid, 'discovered', Works::sourceColumns($work));
        $payload = [
            'source_uuid' => $uuid,
            'language' => $project->language,
            'ocr_fallback_allowed' => false,
            'input' => [
                'kind' => 'discovered',
                'work' => $work,
                'pdf_url' => Works::pdfUrl($work),
                'upload_params' => $this->cloudinary->uploadParams('sources/' . $user->uuid . '/' . $uuid . '/file'),
            ],
        ];
        $job = $this->jobService->submit($this->jobService->create($user, $project, $source, 'extract_source', $payload));

        return ['source' => $this->sources->findByUuid($user, $project, $uuid) ?? $source, 'job' => $job];
    }

    // ------------------------------------------------------ citation chasing

    /** @return list<array<string, mixed>> the works this source cites */
    public function references(Project $project, Source $source): array
    {
        $id = $this->openAlexIdOf($source);
        if ($id === null) {
            return [];
        }
        $key = 'references:' . $id;
        $cached = $this->repository->cached($key);
        if ($cached !== null && is_array($cached['items'] ?? null)) {
            $items = $cached['items'];
        } else {
            $work = $this->work($id);
            $ids = [];
            foreach (is_array($work['referenced_works'] ?? null) ? $work['referenced_works'] : [] as $reference) {
                $referenceId = Works::openAlexId($reference);
                if ($referenceId !== null) {
                    $ids[] = $referenceId;
                }
            }
            $items = $this->external(fn (): array => array_map(
                [Works::class, 'fromOpenAlex'],
                $this->scholarly->worksByIds(array_slice($ids, 0, 50)),
            ));
            usort($items, static fn (array $a, array $b): int => $b['cited_by_count'] <=> $a['cited_by_count']);
            $this->repository->cache($key, 'references', ['items' => $items]);
        }

        /** @var list<array<string, mixed>> $items */
        return $this->markInProject($items, $project);
    }

    /** @return list<array<string, mixed>> the most cited newer works that cite this source */
    public function citedBy(Project $project, Source $source): array
    {
        $id = $this->openAlexIdOf($source);
        if ($id === null) {
            return [];
        }
        $key = 'cited-by:' . $id;
        $cached = $this->repository->cached($key);
        if ($cached !== null && is_array($cached['items'] ?? null)) {
            $items = $cached['items'];
        } else {
            $items = $this->external(fn (): array => array_map([Works::class, 'fromOpenAlex'], $this->scholarly->citing($id)));
            $this->repository->cache($key, 'cited_by', ['items' => $items]);
        }

        /** @var list<array<string, mixed>> $items */
        return $this->markInProject($items, $project);
    }

    // ------------------------------------------------------------ suggestions

    /** @return array<string, mixed> the `QuerySuggestions` shape */
    public function suggestions(Project $project): array
    {
        return $this->repository->suggestions($project->id)
            + ['job' => self::running($this->jobs->latestForProject($project->id, 'suggest_queries'))];
    }

    public function suggest(User $user, Project $project): Job
    {
        $question = trim($project->researchQuestion ?? '');
        if ($question === '') {
            throw DiscoveryException::questionRequired();
        }
        if (self::running($this->jobs->latestForProject($project->id, 'suggest_queries')) !== null) {
            throw DiscoveryException::jobRunning();
        }
        $this->quotas->assert($user, 'ai_requests');
        $job = $this->jobService->submit($this->jobService->create($user, $project, null, 'suggest_queries', [
            'language' => $project->language,
            'research_question' => mb_substr($question, 0, 2000),
            'theme_names' => array_map(static fn (string $name): string => mb_substr($name, 0, 200), $this->repository->themeNames($project->id)),
            'keywords' => array_slice($project->disciplines, 0, 50),
        ]));
        if ($job->status !== 'failed') {
            $this->quotas->increment($user, 'ai_requests');
        }

        return $job;
    }

    // ---------------------------------------------------------- citation map

    /**
     * The graph from the last finished `citation_analysis`. Starts a new run
     * when the project's sources changed since (editors only; not an AI request:
     * it matches references, no language model is involved).
     *
     * @return array<string, mixed> the `CitationGraph` shape
     */
    public function citations(User $user, Project $project, bool $canEdit): array
    {
        $latest = $this->jobs->latestForProject($project->id, 'citation_analysis');
        $job = self::running($latest);
        if ($job === null && $canEdit) {
            $fingerprint = $this->repository->citationFingerprint($project->id);
            $stale = $latest === null || ($latest->payload['_fingerprint'] ?? null) !== $fingerprint;
            $failedJustNow = $latest !== null && $latest->status === 'failed'
                && ($latest->payload['_fingerprint'] ?? null) === $fingerprint;
            if ($stale && !$failedJustNow) {
                $sources = $this->repository->citationInput($project->id);
                if ($sources !== []) {
                    $created = $this->jobService->create($user, $project, null, 'citation_analysis', [
                        '_fingerprint' => $fingerprint,
                        'sources' => $sources,
                    ]);
                    $job = self::running($this->jobService->submit($created));
                }
            }
        }
        $finished = $this->jobs->latestSucceededForProject($project->id, 'citation_analysis');

        return $this->repository->citationGraph($project->id) + [
            'generated_at' => $finished?->finishedAt?->format(DATE_ATOM),
            'job' => $job,
        ];
    }

    // ----------------------------------------------------------------- helpers

    /** @return array{0: list<array<string, mixed>>, 1: int} */
    private function fetch(string $query, bool $openAccessOnly, int $page): array
    {
        $items = [];
        $total = 0;
        $openAlexFailed = false;
        try {
            $found = $this->scholarly->searchOpenAlex($query, $openAccessOnly, $page, self::PER_PAGE);
            $total = min($found['total'], 5 * self::PER_PAGE);
            foreach ($found['works'] as $work) {
                $presented = Works::fromOpenAlex($work);
                if ($presented['openalex_id'] !== null && $presented['title'] !== '') {
                    $items[] = $presented;
                }
            }
        } catch (Throwable $exception) {
            $openAlexFailed = true;
            $this->logger->warning('OpenAlex search failed.', ['exception' => $exception::class]);
        }

        if ($page === 1) {
            try {
                $byDoi = [];
                foreach ($items as $index => $item) {
                    if ($item['doi'] !== null) {
                        $byDoi[$item['doi']] = $index;
                    }
                }
                foreach ($this->scholarly->searchSemanticScholar($query, self::PER_PAGE) as $paper) {
                    $other = Works::fromSemanticScholar($paper);
                    if ($other['title'] === '' || ($openAccessOnly && !$other['open_access'])) {
                        continue;
                    }
                    if ($other['doi'] !== null && isset($byDoi[$other['doi']])) {
                        $index = $byDoi[$other['doi']];
                        $items[$index]['abstract'] ??= $other['abstract'];
                        continue;
                    }
                    if ($openAlexFailed || count($items) < self::PER_PAGE) {
                        $items[] = $other;
                        $total = max($total, count($items));
                    }
                }
            } catch (Throwable $exception) {
                $this->logger->warning('Semantic Scholar search failed.', ['exception' => $exception::class]);
                if ($openAlexFailed) {
                    throw DiscoveryException::unavailable();
                }
            }
        } elseif ($openAlexFailed) {
            throw DiscoveryException::unavailable();
        }

        return [$items, $total];
    }

    /** @return array<string, mixed>|null */
    private function work(string $openAlexId): ?array
    {
        $key = 'work:' . $openAlexId;
        $cached = $this->repository->cached($key);
        if ($cached !== null && isset($cached['id'])) {
            unset($cached['_cached_at']);

            return $cached;
        }
        $work = $this->external(fn (): ?array => $this->scholarly->work($openAlexId));
        if ($work !== null) {
            $this->repository->cache($key, 'work', $work);
        }

        return $work;
    }

    /** The source's OpenAlex ID, looked up by DOI (and saved) the first time. */
    private function openAlexIdOf(Source $source): ?string
    {
        $ids = $this->repository->sourceIds($source->id);
        if ($ids['openalex_id'] !== null) {
            return $ids['openalex_id'];
        }
        if ($ids['doi'] === null) {
            return null;
        }
        $work = $this->work($ids['doi']);
        $id = Works::openAlexId($work['id'] ?? null);
        if ($id !== null) {
            $this->repository->saveOpenAlexId($source->id, $id);
        }

        return $id;
    }

    /**
     * @template T
     * @param callable(): T $call
     * @return T
     */
    private function external(callable $call): mixed
    {
        try {
            return $call();
        } catch (Throwable $exception) {
            $this->logger->warning('Paper database request failed.', ['exception' => $exception::class]);
            throw DiscoveryException::unavailable();
        }
    }

    /**
     * @param list<array<string, mixed>> $items
     * @return list<array<string, mixed>>
     */
    private function markInProject(array $items, Project $project): array
    {
        $keys = $this->repository->projectKeys($project->id);
        foreach ($items as $index => $item) {
            $items[$index]['in_project'] = (is_string($item['openalex_id'] ?? null) && isset($keys['openalex'][$item['openalex_id']]))
                || (is_string($item['doi'] ?? null) && isset($keys['doi'][$item['doi']]));
        }

        return $items;
    }

    /**
     * Relevance = cosine similarity of each work (title + abstract) to the
     * research question, best first. Keeps the database's order if the AI host is down.
     *
     * @param list<array<string, mixed>> $items
     * @return list<array<string, mixed>>
     */
    private function rank(array $items, Project $project): array
    {
        $question = trim($project->researchQuestion ?? '') !== '' ? (string) $project->researchQuestion : $project->title;
        if ($items === [] || trim($question) === '') {
            return $items;
        }
        $texts = [mb_substr($question, 0, 2000)];
        foreach (array_slice($items, 0, 31) as $item) {
            $texts[] = mb_substr(trim($item['title'] . '. ' . ($item['abstract'] ?? '')), 0, 4000);
        }
        try {
            $vectors = $this->ai->embed($texts);
        } catch (Throwable $exception) {
            $this->logger->info('Discovery ranking skipped: embedding failed.', ['exception' => $exception::class]);

            return $items;
        }
        $query = $vectors[0] ?? null;
        if (!is_array($query)) {
            return $items;
        }
        foreach ($items as $index => $item) {
            $vector = $vectors[$index + 1] ?? null;
            $items[$index]['relevance'] = is_array($vector) ? round(max(0.0, min(1.0, Vectors::cosine($query, $vector))), 4) : null;
        }
        usort($items, static fn (array $a, array $b): int => ($b['relevance'] ?? -1) <=> ($a['relevance'] ?? -1));

        return $items;
    }

    /** @return array<string, mixed>|null the job while it is queued or running */
    private static function running(?Job $job): ?array
    {
        return $job !== null && in_array($job->status, ['queued', 'running'], true) ? $job->toArray() : null;
    }
}
