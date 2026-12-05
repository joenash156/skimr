<?php

declare(strict_types=1);

namespace App\Ai;

use App\Media\CloudinaryService;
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
        private readonly CloudinaryService $cloudinary,
        private readonly Clock $clock,
        private readonly LoggerInterface $logger,
    ) {
    }

    /** Job types this PHP side knows how to save (docs/api/ai-service.md §6). */
    public const TYPES = ['extract_source', 'cluster_project', 'compare_methods', 'synthesize'];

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
            $remoteId = $this->client->submitJob($job->type, $payload ?? $job->payload);

            return $this->jobs->submitted($job, $remoteId);
        } catch (Throwable $exception) {
            $this->logger->warning('AI job submission failed.', [
                'job_id' => $job->uuid,
                'exception' => $exception,
            ]);
            $this->results->markSourceFailed($job->sourceId ?? 0, 'ai_unavailable');

            return $this->jobs->fail($job, 'ai_unavailable');
        }
    }

    public function refresh(Job $job): Job
    {
        if (in_array($job->status, ['succeeded', 'failed', 'cancelled'], true)) {
            return $job;
        }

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

        $this->jobs->recordUsage($job, $remote['usage']);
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
        $publicId = $this->jobs->sourcePublicId($job);
        if (
            !is_array($input)
            || ($input['kind'] ?? null) !== 'pdf'
            || $publicId === null
        ) {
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
