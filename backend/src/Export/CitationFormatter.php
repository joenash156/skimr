<?php

declare(strict_types=1);

namespace App\Export;

/**
 * Reference-list entries and in-text citations in APA 7, MLA 9 and Harvard
 * (spec F17). Entries come back as parts, each `[text, italic]`, so Word can
 * italicise titles and plain-text callers can join them. Web pages carry
 * their URL and the date they were accessed.
 *
 * A source is the array from ExportRepository::sources().
 */
final class CitationFormatter
{
    public const STYLES = ['apa7', 'mla9', 'harvard'];

    /**
     * @param array<string, mixed> $source
     * @return list<array{0: string, 1: bool}>
     */
    public function reference(array $source, string $style): array
    {
        return match ($style) {
            'mla9' => $this->mla($source),
            'harvard' => $this->harvard($source),
            default => $this->apa($source),
        };
    }

    /** @param array<string, mixed> $source */
    public function referenceText(array $source, string $style): string
    {
        return implode('', array_map(static fn (array $part): string => $part[0], $this->reference($source, $style)));
    }

    /**
     * "(Mensah & Boateng, 2024, p. 3)", "(Mensah and Boateng 3)".
     *
     * @param array<string, mixed> $source
     */
    public function inText(array $source, string $style, ?int $page = null): string
    {
        $families = array_map(static fn (array $author): string => $author['family'] !== '' ? $author['family'] : $author['given'], self::authors($source));
        $year = $source['year'] === null ? 'n.d.' : (string) $source['year'];
        $title = self::shortTitle($source);
        if ($style === 'mla9') {
            $who = match (count($families)) {
                0 => '“' . $title . '”',
                1 => $families[0],
                2 => $families[0] . ' and ' . $families[1],
                default => $families[0] . ' et al.',
            };

            return '(' . $who . ($page === null ? '' : ' ' . $page) . ')';
        }
        $and = $style === 'harvard' ? ' and ' : ' & ';
        $who = match (count($families)) {
            0 => $title,
            1 => $families[0],
            2 => $families[0] . $and . $families[1],
            default => $families[0] . ' et al.',
        };

        return '(' . $who . ', ' . $year . ($page === null ? '' : ', p. ' . $page) . ')';
    }

    // -------------------------------------------------------------------- APA 7

    /**
     * @param array<string, mixed> $source
     * @return list<array{0: string, 1: bool}>
     */
    private function apa(array $source): array
    {
        $names = array_map(static fn (array $a): string => self::familyInitials($a), self::authors($source));
        $authors = match (count($names)) {
            0 => '',
            1 => $names[0],
            2 => $names[0] . ', & ' . $names[1],
            default => count($names) <= 20
                ? implode(', ', array_slice($names, 0, -1)) . ', & ' . $names[count($names) - 1]
                : implode(', ', array_slice($names, 0, 19)) . ', … ' . $names[count($names) - 1],
        };
        $year = '(' . ($source['year'] ?? 'n.d.') . ').';
        $title = self::sentence((string) $source['title']);
        $venue = self::text($source['venue']);
        $parts = [];
        $lead = $authors === '' ? $title . ' ' . $year : self::stop($authors) . ' ' . $year;
        switch ($source['work_type']) {
            case 'journal_article':
                $parts[] = [($authors === '' ? $lead : $lead . ' ' . $title) . ' ', false];
                if ($venue !== null) {
                    $parts[] = [$venue, true];
                    $parts[] = [($source['page_range'] !== null ? ', ' . $source['page_range'] : '') . '. ', false];
                }
                break;
            case 'book':
            case 'report':
            case 'thesis':
                if ($authors !== '') {
                    $parts[] = [$lead . ' ', false];
                    $parts[] = [$title, true];
                    $parts[] = [' ', false];
                } else {
                    $parts[] = [$title, true];
                    $parts[] = [' ' . $year . ' ', false];
                }
                $publisher = self::text($source['publisher']);
                if ($publisher !== null) {
                    $parts[] = [self::stop($publisher) . ' ', false];
                }
                break;
            case 'chapter':
                $parts[] = [($authors === '' ? $lead : $lead . ' ' . $title) . ' ', false];
                if ($venue !== null) {
                    $parts[] = ['In ', false];
                    $parts[] = [$venue, true];
                    $parts[] = [($source['page_range'] !== null ? ' (pp. ' . $source['page_range'] . ')' : '') . '. ', false];
                }
                break;
            case 'web_page':
                $parts[] = [$authors === '' ? $title . ' ' : $lead . ' ', false];
                if ($authors !== '') {
                    $parts[] = [$title, true];
                    $parts[] = [' ', false];
                } else {
                    $parts[] = [$year . ' ', false];
                }
                if ($venue !== null) {
                    $parts[] = [self::stop($venue) . ' ', false];
                }
                $accessed = self::date($source['accessed_at'], 'F j, Y');
                if ($accessed !== null && $source['url'] !== null) {
                    return [...$parts, ['Retrieved ' . $accessed . ', from ' . $source['url'], false]];
                }
                break;
            default:
                $parts[] = [($authors === '' ? $lead : $lead . ' ' . $title) . ' ', false];
                if ($venue !== null) {
                    $parts[] = [$venue, true];
                    $parts[] = ['. ', false];
                }
        }
        $link = self::link($source);
        if ($link !== null) {
            $parts[] = [$link, false];
        }

        return self::trimEnd($parts);
    }

    // -------------------------------------------------------------------- MLA 9

    /**
     * @param array<string, mixed> $source
     * @return list<array{0: string, 1: bool}>
     */
    private function mla(array $source): array
    {
        $authors = self::authors($source);
        $first = $authors[0] ?? null;
        $lead = match (true) {
            $first === null => '',
            count($authors) === 1 => self::familyGiven($first),
            count($authors) === 2 => self::familyGiven($first) . ', and ' . self::givenFamily($authors[1]),
            default => self::familyGiven($first) . ', et al',
        };
        $parts = $lead === '' ? [] : [[self::stop($lead) . ' ', false]];
        $title = self::title((string) $source['title']);
        $venue = self::text($source['venue']);
        $year = $source['year'] === null ? null : (string) $source['year'];
        if (in_array($source['work_type'], ['book', 'report', 'thesis'], true)) {
            $parts[] = [$title, true];
            $parts[] = ['. ', false];
            $tail = array_filter([self::text($source['publisher']), $year]);
            if ($tail !== []) {
                $parts[] = [implode(', ', $tail) . '. ', false];
            }
        } else {
            $parts[] = ['“' . self::stop($title) . '” ', false];
            if ($venue !== null) {
                $parts[] = [$venue, true];
            }
            $tail = array_filter([
                $venue !== null ? '' : null,
                $year,
                $source['page_range'] !== null ? 'pp. ' . $source['page_range'] : null,
            ], static fn (?string $value): bool => $value !== null && $value !== '');
            $parts[] = [($tail === [] ? '' : ($venue !== null ? ', ' : '') . implode(', ', $tail)) . '. ', false];
        }
        $link = self::link($source, false);
        if ($link !== null) {
            $parts[] = [self::stop($link) . ' ', false];
        }
        $accessed = self::date($source['accessed_at'], 'j M. Y');
        if ($source['work_type'] === 'web_page' && $accessed !== null) {
            $parts[] = ['Accessed ' . $accessed . '.', false];
        }

        return self::trimEnd($parts);
    }

    // ------------------------------------------------------------------ Harvard

    /**
     * @param array<string, mixed> $source
     * @return list<array{0: string, 1: bool}>
     */
    private function harvard(array $source): array
    {
        $names = array_map(static fn (array $a): string => self::familyInitials($a, false), self::authors($source));
        $authors = match (count($names)) {
            0 => '',
            1 => $names[0],
            default => implode(', ', array_slice($names, 0, -1)) . ' and ' . $names[count($names) - 1],
        };
        $year = '(' . ($source['year'] ?? 'no date') . ')';
        $title = self::title((string) $source['title']);
        $venue = self::text($source['venue']);
        $parts = [];
        $lead = $authors === '' ? '' : $authors . ' ' . $year . ' ';
        if (in_array($source['work_type'], ['book', 'report', 'thesis', 'web_page'], true)) {
            if ($lead === '') {
                $parts[] = [$title, true];
                $parts[] = [' ' . $year . '. ', false];
            } else {
                $parts[] = [$lead, false];
                $parts[] = [$title, true];
                $parts[] = ['. ', false];
            }
            $publisher = self::text($source['publisher'] ?? null) ?? ($source['work_type'] === 'web_page' ? $venue : null);
            if ($publisher !== null) {
                $parts[] = [self::stop($publisher) . ' ', false];
            }
        } else {
            $parts[] = [($lead === '' ? '‘' . $title . '’ ' . $year : $lead . '‘' . $title . '’') . ', ', false];
            if ($venue !== null) {
                $parts[] = [$venue, true];
            }
            $parts[] = [($source['page_range'] !== null ? ', pp. ' . $source['page_range'] : '') . '. ', false];
        }
        $link = self::link($source);
        if ($link !== null) {
            $parts[] = [str_starts_with($link, 'https://doi.org/') ? 'doi:' . substr($link, 16) . '.' : 'Available at: ' . $link, false];
            $accessed = self::date($source['accessed_at'], 'j F Y');
            if (!str_starts_with($link, 'https://doi.org/') && $accessed !== null) {
                $parts[] = [' (Accessed: ' . $accessed . ').', false];
            }
        }

        return self::trimEnd($parts);
    }

    // ----------------------------------------------------------------- helpers

    /**
     * @param array<string, mixed> $source
     * @return list<array{given: string, family: string}>
     */
    private static function authors(array $source): array
    {
        $authors = [];
        foreach (is_array($source['authors'] ?? null) ? $source['authors'] : [] as $author) {
            $given = is_array($author) && is_string($author['given'] ?? null) ? trim($author['given']) : '';
            $family = is_array($author) && is_string($author['family'] ?? null) ? trim($author['family']) : '';
            if ($given !== '' || $family !== '') {
                $authors[] = ['given' => $given, 'family' => $family];
            }
        }

        return $authors;
    }

    /** @param array{given: string, family: string} $author "Mensah, A. K." (APA) or "Mensah, A.K." (Harvard) */
    private static function familyInitials(array $author, bool $spaced = true): string
    {
        if ($author['family'] === '') {
            return $author['given'];
        }
        $initials = [];
        foreach (preg_split('/[\s\-]+/u', $author['given']) ?: [] as $name) {
            if ($name !== '') {
                $initials[] = mb_strtoupper(mb_substr($name, 0, 1)) . '.';
            }
        }

        return $author['family'] . ($initials === [] ? '' : ', ' . implode($spaced ? ' ' : '', $initials));
    }

    /** @param array{given: string, family: string} $author */
    private static function familyGiven(array $author): string
    {
        return $author['family'] === '' ? $author['given'] : $author['family'] . ($author['given'] === '' ? '' : ', ' . $author['given']);
    }

    /** @param array{given: string, family: string} $author */
    private static function givenFamily(array $author): string
    {
        return trim($author['given'] . ' ' . $author['family']);
    }

    /** @param array<string, mixed> $source */
    private static function link(array $source, bool $withScheme = true): ?string
    {
        $doi = is_string($source['doi'] ?? null) && $source['doi'] !== '' ? $source['doi'] : null;
        if ($doi !== null) {
            $doi = (string) preg_replace('~^(?:https?://(?:dx\.)?doi\.org/|doi:)~i', '', $doi);

            return $withScheme ? 'https://doi.org/' . $doi : 'doi.org/' . $doi;
        }
        $url = is_string($source['url'] ?? null) && $source['url'] !== '' ? $source['url'] : null;

        return $url === null ? null : ($withScheme ? $url : (string) preg_replace('~^https?://~i', '', $url));
    }

    /** @param array<string, mixed> $source */
    private static function shortTitle(array $source): string
    {
        $words = preg_split('/\s+/u', trim((string) $source['title'])) ?: [];

        return implode(' ', array_slice($words, 0, 4)) . (count($words) > 4 ? '…' : '');
    }

    /** APA titles: sentence case is the user's to fix; we only tidy spaces and end with a stop. */
    private static function sentence(string $title): string
    {
        return self::stop(self::title($title));
    }

    private static function title(string $title): string
    {
        $title = trim((string) preg_replace('/\s+/u', ' ', $title));

        return $title === '' ? 'Untitled' : rtrim($title, '.');
    }

    private static function stop(string $text): string
    {
        $text = rtrim($text);

        return preg_match('/[.?!]$/u', $text) === 1 ? $text : $text . '.';
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    private static function date(mixed $value, string $format): ?string
    {
        if (!is_string($value) || $value === '') {
            return null;
        }
        try {
            return (new \DateTimeImmutable($value, new \DateTimeZone('UTC')))->format($format);
        } catch (\Exception) {
            return null;
        }
    }

    /**
     * @param list<array{0: string, 1: bool}> $parts
     * @return list<array{0: string, 1: bool}>
     */
    private static function trimEnd(array $parts): array
    {
        $parts = array_values(array_filter($parts, static fn (array $part): bool => $part[0] !== ''));
        $last = count($parts) - 1;
        if ($last >= 0) {
            $parts[$last][0] = rtrim($parts[$last][0]);
        }

        return $parts;
    }
}
