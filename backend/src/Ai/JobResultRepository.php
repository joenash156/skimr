<?php

declare(strict_types=1);

namespace App\Ai;

use App\Shared\Clock\Clock;
use Doctrine\DBAL\Connection;
use RuntimeException;

final class JobResultRepository
{
    private const WORK_TYPES = ['journal_article', 'book', 'chapter', 'report', 'web_page', 'thesis', 'other'];

    public function __construct(
        private readonly Connection $db,
        private readonly Clock $clock,
    ) {
    }

    /** @param array<string, mixed> $result */
    public function applyExtractSource(Job $job, array $result): void
    {
        if ($job->sourceId === null || $job->projectId === null) {
            throw new RuntimeException('An extraction job must belong to a project source.');
        }
        $status = $result['status'] ?? null;
        if (!in_array($status, ['ready', 'unreadable', 'abstract_only'], true)) {
            throw new RuntimeException('The extraction result has an unsupported status.');
        }

        $this->db->beginTransaction();
        try {
            $source = $this->db->fetchAssociative(
                'SELECT id, project_id FROM sources WHERE id = :source AND project_id = :project',
                ['source' => $job->sourceId, 'project' => $job->projectId],
            );
            if ($source === false) {
                throw new RuntimeException('The source for the completed extraction no longer exists.');
            }

            // Extraction's own findings only: findings quoted by a synthesis stay with it.
            $this->db->executeStatement(
                "DELETE FROM findings WHERE source_id = ? AND (kind IS NULL OR kind <> 'synthesis')",
                [$job->sourceId],
            );
            $this->db->delete('source_methods', ['source_id' => $job->sourceId]);
            $this->db->delete('source_references', ['source_id' => $job->sourceId]);
            $this->db->delete('source_sections', ['source_id' => $job->sourceId]);
            $this->db->delete('source_chunks', ['source_id' => $job->sourceId]);

            $metadata = is_array($result['metadata'] ?? null) ? $result['metadata'] : [];
            $ocr = is_array($result['ocr'] ?? null) ? $result['ocr'] : [];
            $this->updateSource($job, $status, $result, $metadata, $ocr);
            $methodsStatus = $result['methods_status'] ?? null;
            $this->db->update('sources', [
                'methods_status' => in_array($methodsStatus, ['ok', 'not_found', 'failed'], true) ? $methodsStatus : null,
            ], ['id' => $job->sourceId]);
            if ($status === 'unreadable') {
                $this->db->commit();
                return;
            }
            $this->recordUploadedFile($job, $result);

            $chunkIds = $this->insertChunks($job, $result['chunks'] ?? []);
            $this->insertSections($job, $result['sections'] ?? []);
            $this->insertReferences($job, $result['references'] ?? []);
            $this->insertMethods($job, $result['methods'] ?? null, $chunkIds);
            $this->insertFindings($job, $result['findings'] ?? [], $chunkIds);
            $this->saveOcrText($job, $ocr);
            $this->db->commit();
        } catch (\Throwable $exception) {
            $this->db->rollBack();
            throw $exception;
        }
    }

    /**
     * A link that led to a PDF, or a web page kept as text, was uploaded by
     * Python under the name PHP signed: record it so Files and retries find it.
     *
     * @param array<string, mixed> $result
     */
    private function recordUploadedFile(Job $job, array $result): void
    {
        foreach (['uploaded_public_id' => ['pdf', 'application/pdf'], 'snapshot_public_id' => ['web_snapshot', 'text/plain']] as $key => [$kind, $mime]) {
            $publicId = $result[$key] ?? null;
            if (!is_string($publicId) || $job->sourceUuid === null || !str_contains($publicId, '/sources/') || !str_contains($publicId, '/' . $job->sourceUuid . '/')) {
                continue;
            }
            $this->db->executeStatement(
                'INSERT INTO source_files (source_id, ordinal, kind, cloudinary_public_id, mime, bytes) VALUES (?, 1, ?, ?, ?, 0)
                 ON DUPLICATE KEY UPDATE kind = VALUES(kind), cloudinary_public_id = VALUES(cloudinary_public_id), mime = VALUES(mime)',
                [$job->sourceId, $kind, mb_substr($publicId, 0, 255), $mime],
            );

            return;
        }
    }

    public function markSourceFailed(int $sourceId, string $errorCode): void
    {
        $this->db->update('sources', [
            'status' => 'failed',
            'error_code' => $this->safeErrorCode($errorCode),
            'error_message' => null,
            'updated_at' => $this->now(),
        ], ['id' => $sourceId]);
    }

    /**
     * @param array<string, mixed> $result
     * @param array<string, mixed> $metadata
     * @param array<string, mixed> $ocr
     */
    private function updateSource(Job $job, string $status, array $result, array $metadata, array $ocr): void
    {
        $allowed = [
            'title' => 'title',
            'authors' => 'authors',
            'year' => 'year',
            'venue' => 'venue',
            'publisher' => 'publisher',
            'page_range' => 'page_range',
            'doi' => 'doi',
            'openalex_id' => 'openalex_id',
            'url' => 'url',
            'abstract' => 'abstract',
            'language' => 'language',
            'cited_by_count' => 'cited_by_count',
            'is_peer_reviewed' => 'is_peer_reviewed',
            'page_count' => 'page_count',
        ];
        $values = [];
        foreach ($allowed as $key => $column) {
            if (!array_key_exists($key, $metadata) || $metadata[$key] === null) {
                continue;
            }
            $value = $metadata[$key];
            if ($key === 'authors') {
                if (is_array($value) && array_is_list($value)) {
                    $values[$column] = json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
                }
                continue;
            }
            if ($key === 'is_peer_reviewed') {
                if (is_bool($value)) {
                    $values[$column] = $value ? 1 : 0;
                }
                continue;
            }
            if (in_array($key, ['year', 'cited_by_count', 'page_count'], true)) {
                if (is_int($value) && $value >= 0) {
                    $values[$column] = $value;
                }
                continue;
            }
            if (is_string($value)) {
                $values[$column] = mb_substr($value, 0, match ($key) {
                    'title' => 500,
                    'venue', 'publisher' => 300,
                    'doi' => 255,
                    'openalex_id' => 32,
                    'url' => 2048,
                    'abstract' => 20000,
                    default => 20,
                });
            }
        }
        $workType = $metadata['work_type'] ?? null;
        if (is_string($workType) && in_array($workType, self::WORK_TYPES, true)) {
            $values['work_type'] = $workType;
        }

        $errorCode = $status === 'unreadable' ? $this->safeErrorCode((string) ($result['error_code'] ?? 'unreadable')) : null;
        $confidence = $ocr['mean_confidence'] ?? null;
        $values += [
            'status' => $status,
            'error_code' => $errorCode,
            'error_message' => null,
            'ocr_used' => ($ocr['used'] ?? false) === true ? 1 : 0,
            'ocr_confidence' => is_int($confidence) || is_float($confidence)
                ? round(max(0.0, min(1.0, (float) $confidence)) * 100, 2)
                : null,
            'updated_at' => $this->now(),
        ];
        $this->db->update('sources', $values, ['id' => $job->sourceId]);
    }

    /**
     * @param mixed $chunks
     * @return array<int, array{id: int, text: string, page: ?int}>
     */
    private function insertChunks(Job $job, mixed $chunks): array
    {
        if (!is_array($chunks) || !array_is_list($chunks) || count($chunks) > 600) {
            throw new RuntimeException('The extraction result has an invalid chunks list.');
        }
        $ids = [];
        foreach ($chunks as $chunk) {
            if (!is_array($chunk) || !is_int($chunk['ordinal'] ?? null) || $chunk['ordinal'] < 0 || !is_string($chunk['text'] ?? null)) {
                throw new RuntimeException('The extraction result contains an invalid chunk.');
            }
            $embedding = $chunk['embedding'] ?? null;
            $packedEmbedding = null;
            if ($embedding !== null) {
                if (!is_array($embedding) || !array_is_list($embedding) || count($embedding) !== 384) {
                    throw new RuntimeException('The extraction result contains an invalid embedding.');
                }
                $floats = [];
                foreach ($embedding as $value) {
                    if ((!is_int($value) && !is_float($value)) || !is_finite((float) $value)) {
                        throw new RuntimeException('The extraction result contains a non-finite embedding value.');
                    }
                    $floats[] = (float) $value;
                }
                $packedEmbedding = pack('g*', ...$floats);
            }
            $page = $chunk['page'] ?? null;
            if ($page !== null && (!is_int($page) || $page < 1)) {
                $page = null;
            }
            $sectionKind = is_string($chunk['section_kind'] ?? null) ? mb_substr($chunk['section_kind'], 0, 32) : 'other';
            $this->db->insert('source_chunks', [
                'source_id' => $job->sourceId,
                'project_id' => $job->projectId,
                'section_kind' => $sectionKind,
                'page' => $page,
                'ordinal' => $chunk['ordinal'],
                'text' => $chunk['text'],
                'embedding' => $packedEmbedding,
            ]);
            $ids[$chunk['ordinal']] = [
                'id' => (int) $this->db->lastInsertId(),
                'text' => $chunk['text'],
                'page' => $page,
            ];
        }

        return $ids;
    }

    /** @param mixed $sections */
    private function insertSections(Job $job, mixed $sections): void
    {
        if (!is_array($sections) || !array_is_list($sections)) {
            throw new RuntimeException('The extraction result has an invalid sections list.');
        }
        foreach ($sections as $section) {
            if (!is_array($section) || !is_int($section['ordinal'] ?? null) || $section['ordinal'] < 0) {
                throw new RuntimeException('The extraction result contains an invalid section.');
            }
            $this->db->insert('source_sections', [
                'source_id' => $job->sourceId,
                'kind' => mb_substr((string) ($section['kind'] ?? 'other'), 0, 32),
                'heading' => is_string($section['heading'] ?? null) ? mb_substr($section['heading'], 0, 500) : null,
                'page_start' => self::positiveIntOrNull($section['page_start'] ?? null),
                'page_end' => self::positiveIntOrNull($section['page_end'] ?? null),
                'ordinal' => $section['ordinal'],
            ]);
        }
    }

    /** @param mixed $references */
    private function insertReferences(Job $job, mixed $references): void
    {
        if (!is_array($references) || !array_is_list($references)) {
            throw new RuntimeException('The extraction result has an invalid references list.');
        }
        foreach ($references as $reference) {
            if (!is_array($reference) || !is_string($reference['raw_text'] ?? null) || trim($reference['raw_text']) === '') {
                throw new RuntimeException('The extraction result contains an invalid reference.');
            }
            $this->db->insert('source_references', [
                'source_id' => $job->sourceId,
                'raw_text' => $reference['raw_text'],
                'doi' => is_string($reference['doi'] ?? null) ? mb_substr($reference['doi'], 0, 255) : null,
                'title' => is_string($reference['title'] ?? null) ? mb_substr($reference['title'], 0, 500) : null,
                'year' => self::positiveIntOrNull($reference['year'] ?? null),
            ]);
        }
    }

    /**
     * @param mixed $methods
     * @param array<int, array{id: int, text: string, page: ?int}> $chunkIds
     */
    private function insertMethods(Job $job, mixed $methods, array $chunkIds): void
    {
        if ($methods === null) {
            return;
        }
        if (!is_array($methods)) {
            throw new RuntimeException('The extraction result has invalid methods.');
        }

        $countries = $methods['countries'] ?? [];
        if (!is_array($countries) || !array_is_list($countries)) {
            $countries = [];
        }
        $this->db->insert('source_methods', [
            'source_id' => $job->sourceId,
            'design' => is_string($methods['design'] ?? null) ? mb_substr($methods['design'], 0, 80) : null,
            'sample_size' => self::positiveIntOrNull($methods['sample_size'] ?? null),
            'countries' => json_encode($countries, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'period_start' => self::positiveIntOrNull($methods['period_start'] ?? null),
            'period_end' => self::positiveIntOrNull($methods['period_end'] ?? null),
            'data_collection' => is_string($methods['data_collection'] ?? null) ? $methods['data_collection'] : null,
            'analysis' => is_string($methods['analysis'] ?? null) ? $methods['analysis'] : null,
            'population' => is_string($methods['population'] ?? null) ? $methods['population'] : null,
        ]);

        $evidence = $methods['evidence'] ?? null;
        if (!is_array($evidence)) {
            return;
        }
        foreach ($evidence as $field => $item) {
            if (!is_string($field) || !is_array($item) || !is_string($item['quote'] ?? null)) {
                continue;
            }
            $ordinal = $item['chunk_ordinal'] ?? null;
            if (!is_int($ordinal) || !isset($chunkIds[$ordinal])) {
                continue;
            }
            $value = $methods[$field] ?? null;
            if ((!is_string($value) && !is_int($value) && !is_float($value)) || !self::quoteMatches($chunkIds[$ordinal]['text'], $item['quote'])) {
                continue;
            }
            $this->insertFinding(
                $job,
                $chunkIds[$ordinal],
                (string) $value,
                $item['quote'],
                'method_' . mb_substr($field, 0, 24),
            );
        }
    }

    /**
     * @param mixed $findings
     * @param array<int, array{id: int, text: string, page: ?int}> $chunkIds
     */
    private function insertFindings(Job $job, mixed $findings, array $chunkIds): void
    {
        if (!is_array($findings) || !array_is_list($findings)) {
            throw new RuntimeException('The extraction result has an invalid findings list.');
        }
        foreach ($findings as $finding) {
            if (
                !is_array($finding)
                || !is_string($finding['text'] ?? null)
                || !is_string($finding['quote'] ?? null)
                || !is_int($finding['chunk_ordinal'] ?? null)
            ) {
                continue;
            }
            $chunk = $chunkIds[$finding['chunk_ordinal']] ?? null;
            if ($chunk === null || !self::quoteMatches($chunk['text'], $finding['quote'])) {
                continue;
            }
            $this->insertFinding(
                $job,
                $chunk,
                $finding['text'],
                $finding['quote'],
                is_string($finding['kind'] ?? null) ? mb_substr($finding['kind'], 0, 40) : 'key_finding',
            );
        }
    }

    /** @param array{id: int, text: string, page: ?int} $chunk */
    private function insertFinding(Job $job, array $chunk, string $text, string $quote, string $kind): void
    {
        if ($text === '' || $quote === '') {
            return;
        }
        $this->db->insert('findings', [
            'project_id' => $job->projectId,
            'source_id' => $job->sourceId,
            'chunk_id' => $chunk['id'],
            'text' => $text,
            'quote' => $quote,
            'page' => $chunk['page'],
            'kind' => $kind,
            'job_id' => $job->id,
        ]);
    }

    /** @param array<string, mixed> $ocr */
    private function saveOcrText(Job $job, array $ocr): void
    {
        $pages = $ocr['pages'] ?? null;
        if (!is_array($pages) || !array_is_list($pages)) {
            return;
        }
        $texts = [];
        foreach ($pages as $page) {
            if (is_array($page) && is_string($page['text'] ?? null)) {
                $texts[] = (string) ($page['ordinal'] ?? (count($texts) + 1)) . "\n" . $page['text'];
            }
        }
        if ($texts !== []) {
            $this->db->executeStatement(
                'UPDATE source_files SET ocr_text = :text WHERE source_id = :source AND ordinal = 1',
                ['text' => implode("\n\n", $texts), 'source' => $job->sourceId],
            );
        }
    }

    /** Spec 6.4 check 2: the quote appears in the passage once both are normalised. */
    public static function quoteMatches(string $text, string $quote): bool
    {
        $normalize = static function (string $value): string {
            $value = strtr($value, [
                '“' => '"', '”' => '"', '„' => '"', '‟' => '"',
                '‘' => "'", '’' => "'", '‚' => "'", '‛' => "'",
            ]);
            $value = preg_replace('/-\s*\R\s*/u', '', $value) ?? $value;
            $value = preg_replace('/\s+/u', ' ', $value) ?? $value;

            return mb_strtolower(trim($value));
        };
        $normalizedQuote = $normalize($quote);

        return $normalizedQuote !== '' && str_contains($normalize($text), $normalizedQuote);
    }

    private static function positiveIntOrNull(mixed $value): ?int
    {
        return is_int($value) && $value >= 1 ? $value : null;
    }

    private function safeErrorCode(string $code): string
    {
        return preg_match('/^[a-z][a-z0-9_]{0,63}$/', $code) === 1 ? $code : 'unreadable';
    }

    private function now(): string
    {
        return $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.v');
    }
}
