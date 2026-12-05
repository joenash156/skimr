<?php

declare(strict_types=1);

namespace App\Discovery;

/**
 * Turns OpenAlex and Semantic Scholar records into the API's `Work` shape
 * (docs/api/openapi.yaml), and into the columns of a `discovered` source.
 */
final class Works
{
    private const ABSTRACT_CHARS = 3000;

    /** `https://openalex.org/W123` → `W123`; null when it isn't a work ID. */
    public static function openAlexId(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $id = strtoupper((string) preg_replace('~^https?://openalex\.org/~i', '', trim($value)));

        return preg_match('/^W[0-9]{1,12}$/', $id) === 1 ? $id : null;
    }

    /** Any DOI form (`https://doi.org/10.x/Y`, `doi:10.x/y`) → lowercase `10.x/y`. */
    public static function doi(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $doi = strtolower(trim((string) preg_replace('~^(?:https?://(?:dx\.)?doi\.org/|doi:)~i', '', trim($value))));

        return preg_match('~^10\.[0-9]{4,9}/\S+$~', $doi) === 1 ? mb_substr($doi, 0, 255) : null;
    }

    /**
     * The direct PDF link of an open-access work, if OpenAlex knows one.
     *
     * @param array<string, mixed> $work
     */
    public static function pdfUrl(array $work): ?string
    {
        $locations = [$work['best_oa_location'] ?? null, $work['primary_location'] ?? null];
        foreach (is_array($work['locations'] ?? null) ? $work['locations'] : [] as $location) {
            $locations[] = $location;
        }
        foreach ($locations as $location) {
            $url = is_array($location) ? ($location['pdf_url'] ?? null) : null;
            if (is_string($url) && preg_match('~^https?://~i', $url) === 1) {
                return $url;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $work an OpenAlex work
     * @return array<string, mixed> the `Work` shape (relevance and in_project filled in later)
     */
    public static function fromOpenAlex(array $work): array
    {
        $doi = self::doi($work['doi'] ?? null);
        $venue = $work['primary_location']['source']['display_name'] ?? null;
        $landing = $work['primary_location']['landing_page_url'] ?? null;

        return [
            'openalex_id' => self::openAlexId($work['id'] ?? null),
            'doi' => $doi,
            'title' => self::text($work['display_name'] ?? $work['title'] ?? null) ?? '',
            'authors' => self::openAlexAuthors($work),
            'year' => is_int($work['publication_year'] ?? null) ? $work['publication_year'] : null,
            'venue' => self::text($venue),
            'cited_by_count' => is_int($work['cited_by_count'] ?? null) ? max(0, $work['cited_by_count']) : 0,
            'open_access' => self::pdfUrl($work) !== null,
            'abstract' => self::abstract($work['abstract_inverted_index'] ?? null),
            'relevance' => null,
            'in_project' => false,
            'url' => $doi !== null ? 'https://doi.org/' . $doi : (is_string($landing) && $landing !== '' ? $landing : null),
        ];
    }

    /**
     * A Semantic Scholar paper. It can't be added (adding needs an OpenAlex ID),
     * so it only appears when OpenAlex has no record with the same DOI.
     *
     * @param array<string, mixed> $paper
     * @return array<string, mixed>
     */
    public static function fromSemanticScholar(array $paper): array
    {
        $doi = self::doi($paper['externalIds']['DOI'] ?? null);
        $authors = [];
        foreach (is_array($paper['authors'] ?? null) ? $paper['authors'] : [] as $author) {
            $name = is_array($author) ? self::text($author['name'] ?? null) : null;
            if ($name !== null && count($authors) < 10) {
                $authors[] = $name;
            }
        }
        $abstract = self::text($paper['abstract'] ?? null);

        return [
            'openalex_id' => null,
            'doi' => $doi,
            'title' => self::text($paper['title'] ?? null) ?? '',
            'authors' => $authors,
            'year' => is_int($paper['year'] ?? null) ? $paper['year'] : null,
            'venue' => self::text($paper['venue'] ?? null),
            'cited_by_count' => is_int($paper['citationCount'] ?? null) ? max(0, $paper['citationCount']) : 0,
            'open_access' => is_string($paper['openAccessPdf']['url'] ?? null) && $paper['openAccessPdf']['url'] !== '',
            'abstract' => $abstract === null ? null : mb_substr($abstract, 0, self::ABSTRACT_CHARS),
            'relevance' => null,
            'in_project' => false,
            'url' => $doi !== null ? 'https://doi.org/' . $doi : self::text($paper['url'] ?? null),
        ];
    }

    /**
     * The columns of a `discovered` source made from an OpenAlex work.
     *
     * @param array<string, mixed> $work
     * @return array<string, mixed>
     */
    public static function sourceColumns(array $work): array
    {
        $presented = self::fromOpenAlex($work);
        $authors = [];
        foreach ($presented['authors'] as $name) {
            $parts = preg_split('/\s+/u', (string) $name) ?: [];
            $family = (string) array_pop($parts);
            $authors[] = ['given' => implode(' ', $parts), 'family' => $family];
        }
        $type = is_string($work['type'] ?? null) ? $work['type'] : '';

        return [
            'title' => mb_substr($presented['title'] !== '' ? $presented['title'] : 'Untitled work', 0, 500),
            'authors' => json_encode($authors, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'year' => $presented['year'] !== null && $presented['year'] >= 1000 && $presented['year'] <= 2100 ? $presented['year'] : null,
            'venue' => $presented['venue'] === null ? null : mb_substr($presented['venue'], 0, 300),
            'doi' => $presented['doi'],
            'openalex_id' => $presented['openalex_id'],
            'url' => $presented['url'],
            'abstract' => $presented['abstract'],
            'cited_by_count' => $presented['cited_by_count'],
            'work_type' => match ($type) {
                'article', 'review', 'letter', 'editorial' => 'journal_article',
                'book' => 'book',
                'book-chapter' => 'chapter',
                'report' => 'report',
                'dissertation' => 'thesis',
                default => 'other',
            },
        ];
    }

    /**
     * @param array<string, mixed> $work
     * @return list<string>
     */
    private static function openAlexAuthors(array $work): array
    {
        $names = [];
        foreach (is_array($work['authorships'] ?? null) ? $work['authorships'] : [] as $authorship) {
            $name = is_array($authorship) ? self::text($authorship['author']['display_name'] ?? null) : null;
            if ($name !== null && count($names) < 10) {
                $names[] = $name;
            }
        }

        return $names;
    }

    /** OpenAlex stores abstracts as word → positions; rebuild the text. */
    private static function abstract(mixed $index): ?string
    {
        if (!is_array($index) || $index === []) {
            return null;
        }
        $words = [];
        foreach ($index as $word => $positions) {
            foreach (is_array($positions) ? $positions : [] as $position) {
                if (is_int($position) && $position >= 0 && $position < 5000) {
                    $words[$position] = (string) $word;
                }
            }
        }
        ksort($words);
        $text = trim(implode(' ', $words));

        return $text === '' ? null : mb_substr($text, 0, self::ABSTRACT_CHARS);
    }

    private static function text(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $value = trim((string) preg_replace('/\s+/u', ' ', strip_tags($value)));

        return $value === '' ? null : $value;
    }
}
