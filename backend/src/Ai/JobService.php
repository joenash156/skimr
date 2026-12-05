<?php

declare(strict_types=1);

namespace App\Ai;

use App\Discovery\DiscoveryRepository;
use App\Media\CloudinaryService;
use App\Notifications\Notifier;
use App\Projects\Project;
use App\Research\ResearchResultRepository;
use App\Shared\Clock\Clock;
use App\Shared\Exception\NotFoundException;
use App\Sources\Source;
use App\Users\User;
use Psr\Log\LoggerInterface;
use Throwable;

final class JobService
{
    public function __construct(
        private readonly AiServiceClient $client,
        private readonly AiJobRepository $jobs,
        private readonly JobResultRepository $results,
        private readonly ResearchResultRepository $research,
        private readonly DiscoveryRepository $discovery,
        private readonly CloudinaryService $cloudinary,
        private readonly Clock $clock,
        private readonly LoggerInterface $logger,
        private readonly Notifier $notifier,
    ) {
    }

    private const FINISHED = ['succeeded', 'failed', 'cancelled'];

    /** Job types this PHP side knows how to save (docs/api/ai-service.md §6). */
    public const TYPES = ['extract_source', 'cluster_project', 'compare_methods', 'synthesize', 'suggest_queries', 'citation_analysis'];

    /** @param array<string, mixed> $payload */
    public function create(User $user, Project $project, ?Source $source, string $type, array $payload): Job
    {
        if (!in_array($type, self::TYPES, true)) {
            throw new \InvalidArgumentException(sprintf('Unknown AI job type "%s".', $type));
        }
        if (($type === 'extract_source') !== ($source !== null)) {
            throw new \InvalidArgumentException('Only extract_source jobs belong to a source.');
        }

        return $this->jobs->create($user, $project, $source, $type, $payload);
    }

    /** @param array<string, mixed>|null $payload */
    public function submit(Job $job, ?array $payload = null): Job
    {
        try {
            // Keys starting with "_" are PHP's own notes (e.g. the citation map's fingerprint).
            $remote = array_filter(
                $payload ?? $job->payload,
                static fn (int|string $key): bool => !str_starts_with((string) $key, '_'),
                ARRAY_FILTER_USE_KEY,
            );
            $remoteId = $this->client->submitJob($job->type, $remote);

            return $this->jobs->submitted($job, $remoteId);
        } catch (Throwable $exception) {
            $this->logger->warning('AI job submission failed.', [
                'job_id' => $job->uuid,
                'exception' => $exception,
            ]);
            $this->results->markSourceFailed($job->sourceId ?? 0, 'ai_unavailable');

            // No notification here: the user sees this error at once, and an AI outage
            // must not send one email per upload. The next batch reports this source.
            return $this->jobs->fail($job, 'ai_unavailable');
        }
    }

    public function refresh(Job $job): Job
    {
        if (in_array($job->status, self::FINISHED, true)) {
            return $job;
        }
        $after = $this->advance($job);

        return in_array($after->status, self::FINISHED, true) ? $this->finished($after) : $after;
    }

    /** Tells the user (in-app, and by email if they want it) once a job is over. */
    private function finished(Job $job): Job
    {
        $this->notifier->jobFinished($job);

        return $job;
    }

    private function advance(Job $job): Job
    {

        $now = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'));
        $startedAt = $job->startedAt ?? $job->createdAt;
        if ($startedAt->modify('+15 minutes') <= $now) {
            $this->results->markSourceFailed($job->sourceId ?? 0, 'timed_out');

            return $this->jobs->fail($job, 'timed_out');
        }

        if ($job->lastPolledAt !== null && $job->lastPolledAt->modify('+3 seconds') > $now) {
            return $job;
        }

        if ($job->remoteJobId === null) {
            return $this->resubmitOrFail($job);
        }

        $this->jobs->markPolled($job);
        try {
            $remote = $this->client->getJob($job->remoteJobId);
        } catch (AiServiceException $exception) {
            if ($exception->httpStatus === 404) {
                return $this->resubmitOrFail($job);
            }
            $this->logger->warning('AI job polling failed.', [
                'job_id' => $job->uuid,
                'status' => $exception->httpStatus,
                'error_code' => $exception->errorCode,
            ]);

            return $this->jobs->findById($job->id) ?? $job;
        } catch (Throwable $exception) {
            $this->logger->warning('AI job polling failed.', [
                'job_id' => $job->uuid,
                'exception' => $exception,
            ]);

            return $this->jobs->findById($job->id) ?? $job;
        }

        $status = $remote['status'];
        if ($status === 'queued' || $status === 'running') {
            return $this->jobs->updateProgress($job, $status, $remote['progress']);
        }

        try {
            $this->jobs->recordUsage($job, $remote['usage']);
        } catch (Throwable $exception) {
            // Usage is bookkeeping: it must never stop a finished result from being saved.
            $this->logger->warning('AI usage could not be recorded.', ['job_id' => $job->uuid, 'exception' => $exception::class]);
        }
        if ($status === 'failed') {
            $errorCode = (string) ($remote['error']['code'] ?? 'ai_unavailable');
            $this->results->markSourceFailed($job->sourceId ?? 0, $errorCode);

            return $this->jobs->fail($job, $errorCode);
        }

        try {
            $result = $remote['result'] ?? null;
            if (!is_array($result)) {
                throw new \UnexpectedValueException('The AI service completed a job without a result.');
            }
            match ($job->type) {
                'extract_source' => $this->results->applyExtractSource($job, $result),
                'cluster_project' => $this->research->applyThemes($job, $result),
                'compare_methods' => $this->research->applyMethods($job, $result),
                'synthesize' => $this->research->applySynthesis($job, $result),
                'suggest_queries' => $this->applySuggestions($job, $result),
                'citation_analysis' => $this->discovery->saveCitations($job->projectId ?? 0, $result),
                default => throw new \UnexpectedValueException('No result handler for this job type.'),
            };

            return $this->jobs->succeed($job);
        } catch (Throwable $exception) {
            $this->logger->error('AI job result could not be applied.', [
                'job_id' => $job->uuid,
                'exception' => $exception,
            ]);
            $this->results->markSourceFailed($job->sourceId ?? 0, 'invalid_result');

            return $this->jobs->fail($job, 'invalid_result');
        }
    }

    /** @param array<string, mixed> $result */
    private function applySuggestions(Job $job, array $result): void
    {
        $queries = [];
        foreach (is_array($result['queries'] ?? null) ? $result['queries'] : [] as $query) {
            $text = is_array($query) ? ($query['text'] ?? null) : null;
            if (is_string($text) && trim($text) !== '' && mb_strlen($text) <= 300) {
                $queries[] = ['text' => trim($text), 'rationale' => is_string($query['rationale'] ?? null) ? $query['rationale'] : ''];
            }
        }
        if ($queries === []) {
            throw new \UnexpectedValueException('The AI service suggested no searches.');
        }
        $this->discovery->saveSuggestions($job->projectId ?? 0, array_slice($queries, 0, 8));
    }

    private function resubmitOrFail(Job $job): Job
    {
        if ($job->attempts >= 3) {
            $this->results->markSourceFailed($job->sourceId ?? 0, 'job_lost');

            return $this->jobs->fail($job, 'job_lost');
        }
        $payload = $job->payload;
        if ($job->type !== 'extract_source') {
            // Project-level payloads are self-contained (no signed URLs): send the same again.
            return $this->submit($job, $payload);
        }
        $input = $payload['input'] ?? null;
        $kind = is_array($input) ? ($input['kind'] ?? null) : null;
        if ($kind === 'text') {
            return $this->submit($job, $payload);
        }
        if (in_array($kind, ['url', 'discovered'], true)) {
            // Upload signatures expire after an hour: sign the same asset again.
            $signedId = $input['upload_params']['fields']['public_id'] ?? null;
            if (!is_string($signedId)) {
                $this->results->markSourceFailed($job->sourceId ?? 0, 'job_lost');

                return $this->jobs->fail($job, 'job_lost');
            }
            $payload['input']['upload_params'] = $this->cloudinary->uploadParams($signedId);
            $this->jobs->replacePayload($job, $payload);

            return $this->submit($this->jobs->findById($job->id) ?? $job, $payload);
        }
        $publicId = $this->jobs->sourcePublicId($job);
        if ($kind !== 'pdf' || $publicId === null) {
            $this->results->markSourceFailed($job->sourceId ?? 0, 'job_lost');

            return $this->jobs->fail($job, 'job_lost');
        }

        try {
            $payload['input']['file_url'] = $this->cloudinary->signedUrl($publicId, 900);
            $this->jobs->replacePayload($job, $payload);
            $freshJob = $this->jobs->findById($job->id) ?? throw new NotFoundException();

            return $this->submit($freshJob, $payload);
        } catch (Throwable $exception) {
            $this->logger->warning('Lost AI job could not be resubmitted.', [
                'job_id' => $job->uuid,
                'exception' => $exception,
            ]);
            $this->results->markSourceFailed($job->sourceId ?? 0, 'ai_unavailable');

            return $this->jobs->fail($job, 'ai_unavailable');
        }
    }
}
