<?php

declare(strict_types=1);

namespace App\Sources;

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

    public function __construct(
        private readonly SourceRepository $sources,
        private readonly ProjectPolicy $policy,
        private readonly QuotaService $quotas,
        private readonly CloudinaryService $cloudinary,
        private readonly JobService $jobs,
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

    /** @return array{source: Source, job: \App\Ai\Job} */
    public function retry(User $user, Project $project, Source $source): array
    {
        $this->assertCanEdit($user, $project);
        if (!in_array($source->status, ['failed', 'unreadable'], true)) {
            throw new ConflictException('sources.retry.not_available');
        }
        $publicId = $this->sources->fileForRetry($user, $project, $source);
        if ($publicId === null) {
            throw new ConflictException('sources.retry.file_missing');
        }
        $fileUrl = $this->cloudinary->signedUrl($publicId, 900);
        $this->sources->markProcessing($user, $project, $source);
        $payload = [
            'source_uuid' => $source->uuid,
            'language' => $project->language,
            'ocr_fallback_allowed' => false,
            'input' => ['kind' => 'pdf', 'file_url' => $fileUrl],
        ];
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
