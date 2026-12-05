<?php

declare(strict_types=1);

namespace App\Sources;

use App\Ai\AiJobRepository;
use App\Ai\JobService;
use App\Media\CloudinaryService;
use App\Projects\Project;
use App\Projects\QuotaService;
use App\Security\ProjectPolicy;
use App\Shared\Exception\ConflictException;
use App\Shared\Exception\PayloadTooLargeException;
use App\Shared\Exception\ValidationException;
use App\Users\User;
use Psr\Http\Message\UploadedFileInterface;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;
use Throwable;

final class SourceService
{
    private const MAX_PDF_BYTES = 10485760;
    public const MAX_TEXT_CHARS = 50000;

    public function __construct(
        private readonly SourceRepository $sources,
        private readonly ProjectPolicy $policy,
        private readonly QuotaService $quotas,
        private readonly CloudinaryService $cloudinary,
        private readonly JobService $jobs,
        private readonly AiJobRepository $jobRows,
        private readonly LoggerInterface $logger,
    ) {
    }

    /** @return array{source: Source, job: \App\Ai\Job} */
    public function addPdf(User $user, Project $project, UploadedFileInterface $file): array
    {
        $this->assertCanEdit($user, $project);
        if ($file->getError() !== UPLOAD_ERR_OK) {
            throw new ValidationException(['file' => 'sources.pdf.invalid']);
        }

        $path = $file->getStream()->getMetadata('uri');
        if (!is_string($path) || !is_file($path) || !is_readable($path)) {
            throw new ValidationException(['file' => 'sources.pdf.invalid']);
        }
        $bytes = $file->getSize() ?? filesize($path);
        if (!is_int($bytes) || $bytes <= 0) {
            throw new ValidationException(['file' => 'sources.pdf.invalid']);
        }
        if ($bytes > self::MAX_PDF_BYTES) {
            throw new PayloadTooLargeException('sources.pdf.too_large');
        }

        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($path);
        $handle = fopen($path, 'rb');
        $magic = $handle === false ? false : fread($handle, 5);
        if ($handle !== false) {
            fclose($handle);
        }
        if ($mime !== 'application/pdf' || $magic !== '%PDF-') {
            throw new ValidationException(['file' => 'sources.pdf.invalid']);
        }
        $sha256 = hash_file('sha256', $path);
        if (!is_string($sha256)) {
            throw new ValidationException(['file' => 'sources.pdf.invalid']);
        }
        if ($this->sources->hasDuplicate($user, $project, $sha256)) {
            throw new DuplicateSourceException();
        }
        $this->quotas->assert($user, 'source', $project, $bytes);

        $sourceUuid = Uuid::uuid4()->toString();
        $filename = $file->getClientFilename();
        $title = $filename === null ? 'source.pdf' : trim(basename(str_replace('\\', '/', $filename)));
        $title = $title === '' ? 'source.pdf' : mb_substr($title, 0, 500);
        $publicId = 'sources/' . $user->uuid . '/' . $sourceUuid . '/file';
        $asset = $this->cloudinary->uploadPrivate($path, $publicId, 'raw');

        try {
            $source = $this->sources->createPdf($user, $project, $sourceUuid, $title, $sha256, $mime, $asset);
        } catch (Throwable $exception) {
            try {
                $this->cloudinary->delete($asset['public_id']);
            } catch (Throwable $cleanupException) {
                $this->logger->error('Could not clean up an unrecorded source upload.', [
                    'source_id' => $sourceUuid,
                    'exception' => $cleanupException,
                ]);
            }
            throw $exception;
        }

        $this->quotas->increment($user, 'bytes_uploaded', $asset['bytes']);
        $fileUrl = $this->cloudinary->signedUrl($asset['public_id'], 900);
        $payload = [
            'source_uuid' => $source->uuid,
            'language' => $project->language,
            'ocr_fallback_allowed' => false,
            'input' => ['kind' => 'pdf', 'file_url' => $fileUrl],
        ];
        $job = $this->jobs->create($user, $project, $source, 'extract_source', $payload);
        $job = $this->jobs->submit($job, $payload);

        return ['source' => $source, 'job' => $job];
    }

    /**
     * A web page, DOI or arXiv link (F23). Python fetches it; a page it can't
     * read ends `unreadable` with a reason, and the user can upload or paste instead.
     *
     * @return array{source: Source, job: \App\Ai\Job}
     */
    public function addLink(User $user, Project $project, string $url): array
    {
        $this->assertCanEdit($user, $project);
        if ($this->sources->hasLink($user, $project, $url)) {
            throw new DuplicateSourceException('sources.link.duplicate');
        }
        $this->quotas->assert($user, 'source', $project);
        $this->quotas->assert($user, 'links_added');

        $uuid = Uuid::uuid4()->toString();
        $host = (string) parse_url($url, PHP_URL_HOST);
        $source = $this->sources->createPending($user, $project, $uuid, 'url', [
            'title' => mb_substr($host !== '' ? $host : $url, 0, 500),
            'authors' => json_encode([], JSON_THROW_ON_ERROR),
            'url' => $url,
            'work_type' => 'web_page',
        ]);
        $payload = [
            'source_uuid' => $uuid,
            'language' => $project->language,
            'ocr_fallback_allowed' => false,
            'input' => [
                'kind' => 'url',
                'url' => $url,
                'upload_params' => $this->cloudinary->uploadParams('sources/' . $user->uuid . '/' . $uuid . '/file'),
            ],
        ];
        $job = $this->jobs->submit($this->jobs->create($user, $project, $source, 'extract_source', $payload));
        $this->quotas->increment($user, 'links_added');

        return ['source' => $this->sources->findByUuid($user, $project, $uuid) ?? $source, 'job' => $job];
    }

    /**
     * Pasted text with the citation details the user typed (F23).
     *
     * @param array{title: string, text: string, authors: list<array{given: string, family: string}>, year: ?int, publisher: ?string, url: ?string} $values
     * @return array{source: Source, job: \App\Ai\Job}
     */
    public function addText(User $user, Project $project, array $values): array
    {
        $this->assertCanEdit($user, $project);
        $this->quotas->assert($user, 'source', $project);

        $uuid = Uuid::uuid4()->toString();
        $source = $this->sources->createPending($user, $project, $uuid, 'text', [
            'title' => $values['title'],
            'authors' => json_encode($values['authors'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'year' => $values['year'],
            'publisher' => $values['publisher'],
            'url' => $values['url'],
            'work_type' => 'other',
        ]);
        $payload = [
            'source_uuid' => $uuid,
            'language' => $project->language,
            'ocr_fallback_allowed' => false,
            'input' => [
                'kind' => 'text',
                'title' => $values['title'],
                'text' => $values['text'],
                'citation' => [
                    'authors' => $values['authors'],
                    'year' => $values['year'],
                    'publisher' => $values['publisher'],
                    'url' => $values['url'],
                ],
            ],
        ];
        $job = $this->jobs->submit($this->jobs->create($user, $project, $source, 'extract_source', $payload));

        return ['source' => $this->sources->findByUuid($user, $project, $uuid) ?? $source, 'job' => $job];
    }

    /** @return array{source: Source, job: \App\Ai\Job} */
    public function retry(User $user, Project $project, Source $source): array
    {
        $this->assertCanEdit($user, $project);
        if (!in_array($source->status, ['failed', 'unreadable'], true)) {
            throw new ConflictException('sources.retry.not_available');
        }
        if ($source->sourceType === 'pdf') {
            $publicId = $this->sources->fileForRetry($user, $project, $source);
            if ($publicId === null) {
                throw new ConflictException('sources.retry.file_missing');
            }
            $payload = [
                'source_uuid' => $source->uuid,
                'language' => $project->language,
                'ocr_fallback_allowed' => false,
                'input' => ['kind' => 'pdf', 'file_url' => $this->cloudinary->signedUrl($publicId, 900)],
            ];
        } else {
            // Links, pasted text and found papers: send what was sent last time,
            // with a fresh upload signature (they expire after an hour).
            $payload = $this->jobRows->latestForSource($source->id)?->payload;
            if (!is_array($payload) || !is_array($payload['input'] ?? null)) {
                throw new ConflictException('sources.retry.file_missing');
            }
            $signedId = $payload['input']['upload_params']['fields']['public_id'] ?? null;
            if (is_string($signedId)) {
                $payload['input']['upload_params'] = $this->cloudinary->uploadParams($signedId);
            }
        }
        $this->sources->markProcessing($user, $project, $source);
        $job = $this->jobs->create($user, $project, $source, 'extract_source', $payload);
        $job = $this->jobs->submit($job, $payload);

        return ['source' => $this->sources->findByUuid($user, $project, $source->uuid) ?? $source, 'job' => $job];
    }

    private function assertCanEdit(User $user, Project $project): void
    {
        if (!$this->policy->can($user, 'edit', $project)) {
            throw new \App\Shared\Exception\NotFoundException();
        }
    }
}
