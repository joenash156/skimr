<?php

declare(strict_types=1);

namespace App\Export;

/**
 * BibTeX and RIS files of a project's sources (spec F17), for Zotero,
 * Mendeley, EndNote and LaTeX. Web pages keep their URL and accessed date.
 */
final class BibliographyWriter
{
    /** @param list<array<string, mixed>> $sources */
    public function bibtex(array $sources): string
    {
        $keys = [];
        $entries = [];
        foreach ($sources as $source) {
            [$type, $venueField] = match ($source['work_type']) {
                'journal_article' => ['article', 'journal'],
                'book' => ['book', null],
                'chapter' => ['incollection', 'booktitle'],
                'report' => ['techreport', null],
                'thesis' => ['phdthesis', null],
                default => ['misc', 'howpublished'],
            };
            $key = self::key($source);
            $suffix = 'a';
            $base = $key;
            while (isset($keys[$key])) {
                $key = $base . $suffix++;
            }
            $keys[$key] = true;

            $fields = [];
            $authors = self::authors($source);
            if ($authors !== []) {
                $fields['author'] = implode(' and ', array_map(
                    static fn (array $a): string => $a['family'] === '' ? '{' . $a['given'] . '}' : $a['family'] . ($a['given'] === '' ? '' : ', ' . $a['given']),
                    $authors,
                ));
            }
            $fields['title'] = '{' . self::escape((string) $source['title']) . '}';
            $venue = self::text($source['venue']);
            if ($venue !== null && $venueField !== null && $source['work_type'] !== 'web_page') {
                $fields[$venueField] = self::escape($venue);
            }
            $publisher = self::text($source['publisher']);
            if ($publisher !== null) {
                $fields[match ($type) {
                    'techreport' => 'institution',
                    'phdthesis' => 'school',
                    default => 'publisher',
                }] = self::escape($publisher);
            }
            if ($source['year'] !== null) {
                $fields['year'] = (string) $source['year'];
            }
            if ($source['page_range'] !== null) {
                $fields['pages'] = str_replace('-', '--', (string) $source['page_range']);
            }
            $doi = self::text($source['doi']);
            if ($doi !== null) {
                $fields['doi'] = $doi;
            }
            $url = self::text($source['url']);
            if ($url !== null) {
                $fields['url'] = $url;
            }
            $accessed = self::date($source['accessed_at']);
            if ($accessed !== null && $source['work_type'] === 'web_page') {
                $fields['urldate'] = $accessed;
            }

            $lines = [];
            foreach ($fields as $name => $value) {
                $lines[] = '  ' . $name . ' = {' . $value . '}';
            }
            $entries[] = '@' . $type . '{' . $key . ",\n" . implode(",\n", $lines) . "\n}";
        }

        return implode("\n\n", $entries) . "\n";
    }

    /** @param list<array<string, mixed>> $sources */
    public function ris(array $sources): string
    {
        $records = [];
        foreach ($sources as $source) {
            $lines = ['TY  - ' . match ($source['work_type']) {
                'journal_article' => 'JOUR',
                'book' => 'BOOK',
                'chapter' => 'CHAP',
                'report' => 'RPRT',
                'thesis' => 'THES',
                'web_page' => 'ELEC',
                default => 'GEN',
            }];
            foreach (self::authors($source) as $author) {
                $lines[] = 'AU  - ' . ($author['family'] === '' ? $author['given'] : $author['family'] . ($author['given'] === '' ? '' : ', ' . $author['given']));
            }
            $lines[] = 'TI  - ' . self::line((string) $source['title']);
            $venue = self::text($source['venue']);
            if ($venue !== null) {
                $lines[] = ($source['work_type'] === 'journal_article' ? 'JO  - ' : 'T2  - ') . self::line($venue);
            }
            if ($source['year'] !== null) {
                $lines[] = 'PY  - ' . $source['year'];
            }
            if ($source['page_range'] !== null && preg_match('/^\s*(\w+)\s*[-–]\s*(\w+)\s*$/u', (string) $source['page_range'], $pages) === 1) {
                $lines[] = 'SP  - ' . $pages[1];
                $lines[] = 'EP  - ' . $pages[2];
            }
            $publisher = self::text($source['publisher']);
            if ($publisher !== null) {
                $lines[] = 'PB  - ' . self::line($publisher);
            }
            $doi = self::text($source['doi']);
            if ($doi !== null) {
                $lines[] = 'DO  - ' . $doi;
            }
            $url = self::text($source['url']);
            if ($url !== null) {
                $lines[] = 'UR  - ' . $url;
            }
            $accessed = self::date($source['accessed_at']);
            if ($accessed !== null && $source['work_type'] === 'web_page') {
                $lines[] = 'Y2  - ' . str_replace('-', '/', $accessed);
            }
            $abstract = self::text($source['abstract'] ?? null);
            if ($abstract !== null) {
                $lines[] = 'AB  - ' . self::line(mb_substr($abstract, 0, 3000));
            }
            $lines[] = 'ER  - ';
            $records[] = implode("\r\n", $lines);
        }

        return implode("\r\n\r\n", $records) . "\r\n";
    }

    /** @param array<string, mixed> $source "mensah2024cost" */
    private static function key(array $source): string
    {
        $family = self::authors($source)[0]['family'] ?? 'anon';
        $word = '';
        foreach (preg_split('/\s+/u', (string) $source['title']) ?: [] as $candidate) {
            $candidate = self::ascii($candidate);
            if (strlen($candidate) > 3 && !in_array($candidate, ['the', 'and', 'for', 'with', 'from', 'into'], true)) {
                $word = $candidate;
                break;
            }
        }
        $key = self::ascii($family) . ($source['year'] ?? '') . $word;

        return $key === '' ? 'source' : $key;
    }

    private static function ascii(string $value): string
    {
        $value = (string) (iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $value) ?: $value);

        return strtolower((string) preg_replace('/[^A-Za-z0-9]/', '', $value));
    }

    /** Escapes LaTeX's special characters; braces are dropped (they'd unbalance the entry). */
    private static function escape(string $value): string
    {
        $value = str_replace(['{', '}', '\\'], '', self::line($value));

        return (string) preg_replace('/([&%$#_])/', '\\\\$1', $value);
    }

    private static function line(string $value): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $value));
    }

    /**
     * @param array<string, mixed> $source
     * @return list<array{given: string, family: string}>
     */
    private static function authors(array $source): array
    {
        $authors = [];
        foreach (is_array($source['authors'] ?? null) ? $source['authors'] : [] as $author) {
            $given = is_array($author) && is_string($author['given'] ?? null) ? self::line($author['given']) : '';
            $family = is_array($author) && is_string($author['family'] ?? null) ? self::line($author['family']) : '';
            if ($given !== '' || $family !== '') {
                $authors[] = ['given' => $given, 'family' => $family];
            }
        }

        return $authors;
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? self::line($value) : null;
    }

    private static function date(mixed $value): ?string
    {
        if (!is_string($value) || $value === '') {
            return null;
        }
        try {
            return (new \DateTimeImmutable($value, new \DateTimeZone('UTC')))->format('Y-m-d');
        } catch (\Exception) {
            return null;
        }
    }
}
