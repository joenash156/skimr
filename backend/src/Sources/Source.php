<?php

declare(strict_types=1);

namespace App\Sources;

final class Source
{
    /**
     * @param list<array{given: string, family: string}> $authors
     */
    public function __construct(
        public readonly int $id,
        public readonly string $uuid,
        public readonly int $projectId,
        public readonly string $projectUuid,
        public readonly int $addedBy,
        public readonly string $sourceType,
        public readonly string $workType,
        public readonly ?string $title,
        public readonly array $authors,
        public readonly ?int $year,
        public readonly ?string $venue,
        public readonly ?string $publisher,
        public readonly ?string $pageRange,
        public readonly ?string $doi,
        public readonly ?string $url,
        public readonly ?string $accessedAt,
        public readonly ?string $abstract,
        public readonly ?string $language,
        public readonly int $citedByCount,
        public readonly ?bool $isPeerReviewed,
        public readonly bool $ocrUsed,
        public readonly ?float $ocrConfidence,
        public readonly string $status,
        public readonly ?string $errorCode,
        public readonly ?string $errorMessage,
        public readonly ?int $pageCount,
        public readonly \DateTimeImmutable $createdAt,
        public readonly \DateTimeImmutable $updatedAt,
    ) {
    }

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        $authors = $row['authors'] ?? null;
        if (is_string($authors)) {
            $authors = json_decode($authors, true);
        }
        if (!is_array($authors) || !array_is_list($authors)) {
            $authors = [];
        }
        $normalizedAuthors = [];
        foreach ($authors as $author) {
            if (is_array($author)) {
                $normalizedAuthors[] = [
                    'given' => (string) ($author['given'] ?? ''),
                    'family' => (string) ($author['family'] ?? ''),
                ];
            }
        }

        return new self(
            id: (int) $row['id'],
            uuid: (string) $row['uuid'],
            projectId: (int) $row['project_id'],
            projectUuid: (string) ($row['project_uuid'] ?? ''),
            addedBy: (int) $row['added_by'],
            sourceType: (string) $row['source_type'],
            workType: (string) $row['work_type'],
            title: self::stringOrNull($row['title'] ?? null),
            authors: $normalizedAuthors,
            year: isset($row['year']) ? (int) $row['year'] : null,
            venue: self::stringOrNull($row['venue'] ?? null),
            publisher: self::stringOrNull($row['publisher'] ?? null),
            pageRange: self::stringOrNull($row['page_range'] ?? null),
            doi: self::stringOrNull($row['doi'] ?? null),
            url: self::stringOrNull($row['url'] ?? null),
            accessedAt: self::stringOrNull($row['accessed_at'] ?? null),
            abstract: self::stringOrNull($row['abstract'] ?? null),
            language: self::stringOrNull($row['language'] ?? null),
            citedByCount: (int) ($row['cited_by_count'] ?? 0),
            isPeerReviewed: isset($row['is_peer_reviewed']) ? (bool) $row['is_peer_reviewed'] : null,
            ocrUsed: (bool) ($row['ocr_used'] ?? false),
            ocrConfidence: isset($row['ocr_confidence']) ? (float) $row['ocr_confidence'] : null,
            status: (string) $row['status'],
            errorCode: self::stringOrNull($row['error_code'] ?? null),
            errorMessage: self::stringOrNull($row['error_message'] ?? null),
            pageCount: isset($row['page_count']) ? (int) $row['page_count'] : null,
            createdAt: new \DateTimeImmutable((string) $row['created_at'], new \DateTimeZone('UTC')),
            updatedAt: new \DateTimeImmutable((string) $row['updated_at'], new \DateTimeZone('UTC')),
        );
    }

    /**
     * @return array<string, mixed>
     */
    /** @param array<string, mixed>|null $job */
    public function toArray(?string $translatedError = null, ?array $job = null): array
    {
        return [
            'id' => $this->uuid,
            'project_id' => $this->projectUuid,
            'source_type' => $this->sourceType,
            'work_type' => $this->workType,
            'title' => $this->title,
            'authors' => $this->authors,
            'year' => $this->year,
            'venue' => $this->venue,
            'publisher' => $this->publisher,
            'page_range' => $this->pageRange,
            'doi' => $this->doi,
            'url' => $this->url,
            'accessed_at' => $this->accessedAt,
            'abstract' => $this->abstract,
            'language' => $this->language,
            'cited_by_count' => $this->citedByCount,
            'is_peer_reviewed' => $this->isPeerReviewed,
            'ocr_used' => $this->ocrUsed,
            'ocr_confidence' => $this->ocrConfidence,
            'page_count' => $this->pageCount,
            'status' => $this->status,
            'error_code' => $this->errorCode,
            'error_message' => $translatedError,
            'job' => $job,
            'created_at' => $this->createdAt->format(DATE_ATOM),
            'updated_at' => $this->updatedAt->format(DATE_ATOM),
        ];
    }

    private static function stringOrNull(mixed $value): ?string
    {
        return $value === null ? null : (string) $value;
    }
}
