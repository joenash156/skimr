<?php

declare(strict_types=1);

namespace App\Public\Synthesis;

use App\Export\CitationFormatter;
use App\Export\ExportRepository;
use App\Projects\ProjectRepository;
use App\Projects\Sharing\PublishedSynthesisRepository;
use App\Research\ResearchService;
use App\Users\UserRepository;

/**
 * What a public synthesis page shows (F19), built from the same synthesis the
 * dashboard reads: theme headings, findings with a short quote, an APA 7
 * citation and a link to the original source, AI interpretations with the
 * findings they rest on, the owner's notes, and the references. Never full
 * text, files, snapshots or images (spec 6.7).
 */
final class PublicSynthesisPage
{
    public const STYLE = 'apa7';

    public function __construct(
        private readonly PublishedSynthesisRepository $published,
        private readonly ProjectRepository $projects,
        private readonly ResearchService $research,
        private readonly ExportRepository $exports,
        private readonly CitationFormatter $citations,
        private readonly UserRepository $users,
    ) {
    }

    /**
     * @return array<string, mixed>|false|null the page; false once it was taken
     *         down (or its project deleted), so it answers 410; null if the slug never existed
     */
    public function find(string $slug): array|false|null
    {
        $row = $this->published->findBySlug($slug);
        if ($row === null) {
            return null;
        }
        $project = $this->projects->findById($row['project_id']);
        if ($project === null || !$row['is_public'] || $row['published_at'] === null) {
            return false;
        }
        $synthesis = $this->research->synthesis($project, $row['uuid']);
        $sources = [];
        foreach ($this->exports->sources($project->id) as $source) {
            $sources[$source['id']] = $source;
        }
        $owner = $this->users->findById($project->ownerId);

        $numbers = [];
        foreach ($synthesis['items'] as $item) {
            if ($item['kind'] === 'finding') {
                $numbers[$item['key']] = count($numbers) + 1;
            }
        }
        $items = [];
        $cited = [];
        foreach ($synthesis['items'] as $item) {
            $entry = ['kind' => $item['kind'], 'text' => (string) $item['text']];
            if ($item['kind'] === 'finding') {
                $finding = $item['finding'];
                $source = $sources[$finding['source']['id']] ?? null;
                $page = is_int($finding['page']) ? $finding['page'] : null;
                if ($source !== null) {
                    $cited[$source['id']] = $source;
                }
                $entry += [
                    'number' => $numbers[$item['key']],
                    'text' => (string) $finding['text'],
                    'quote' => ShortQuote::of((string) $finding['quote']),
                    'page' => $page,
                    'citation' => $source === null ? null : $this->citations->inText($source, self::STYLE, $page),
                    'source_title' => $source['title'] ?? $finding['source']['title'] ?? null,
                    'link' => $source === null ? null : self::link($source),
                ];
            } elseif ($item['kind'] === 'interpretation') {
                $entry['based_on'] = array_map(static fn (int $key): int => $numbers[$key] ?? 0, $item['supported_by'] ?? []);
            }
            $items[] = $entry;
        }

        $references = array_map(fn (array $source): array => [
            'parts' => $this->citations->reference($source, self::STYLE),
            'link' => self::link($source),
            'sort' => $this->citations->referenceText($source, self::STYLE),
        ], array_values($cited));
        usort($references, static fn (array $a, array $b): int => strcasecmp($a['sort'], $b['sort']));

        return [
            'slug' => $slug,
            'title' => $project->title,
            'research_question' => $project->researchQuestion,
            'language' => $synthesis['language'],
            'version' => $synthesis['version'],
            'published_at' => (new \DateTimeImmutable($row['published_at'], new \DateTimeZone('UTC')))->format(DATE_ATOM),
            'author' => $owner === null ? null : trim($owner->firstName . ' ' . $owner->lastName),
            'items' => $items,
            'finding_count' => count($numbers),
            'references' => $references,
            'sources' => array_values($cited),
        ];
    }

    /**
     * The original source: its DOI, else its web address. Only http(s), so a
     * stored address can never become a script link.
     *
     * @param array<string, mixed> $source
     */
    public static function link(array $source): ?string
    {
        $doi = is_string($source['doi'] ?? null) ? trim($source['doi']) : '';
        if ($doi !== '') {
            return 'https://doi.org/' . (string) preg_replace('~^(?:https?://(?:dx\.)?doi\.org/|doi:)~i', '', $doi);
        }
        $url = is_string($source['url'] ?? null) ? trim($source['url']) : '';

        return preg_match('~^https?://[^\s]+$~i', $url) === 1 ? $url : null;
    }
}
