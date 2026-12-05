<?php

declare(strict_types=1);

namespace App\Public\Seo\JsonLd;

/**
 * A public synthesis (spec 12.4): an `Article` whose `citation` lists the
 * sources it quotes, journal articles as `ScholarlyArticle` with their DOI.
 */
final class SynthesisArticle
{
    private const TYPES = [
        'journal_article' => 'ScholarlyArticle',
        'book' => 'Book',
        'chapter' => 'Chapter',
        'report' => 'Report',
        'thesis' => 'Thesis',
        'web_page' => 'WebPage',
    ];

    /**
     * @param array<string, mixed> $page from PublicSynthesisPage::find()
     * @return array<string, mixed>
     */
    public static function build(string $siteUrl, string $url, string $image, array $page): array
    {
        $article = [
            '@type' => 'Article',
            '@id' => $url . '#article',
            'headline' => mb_substr((string) $page['title'], 0, 110),
            'inLanguage' => $page['language'],
            'datePublished' => $page['published_at'],
            'dateModified' => $page['published_at'],
            'mainEntityOfPage' => $url,
            'url' => $url,
            'image' => $image,
            'publisher' => ['@id' => $siteUrl . '/#organization'],
        ];
        if (is_string($page['author'] ?? null) && $page['author'] !== '') {
            $article['author'] = ['@type' => 'Person', 'name' => $page['author']];
        }
        if (is_string($page['research_question'] ?? null) && trim($page['research_question']) !== '') {
            $article['about'] = trim($page['research_question']);
        }
        $citations = array_map(self::citation(...), $page['sources']);
        if ($citations !== []) {
            $article['citation'] = $citations;
        }

        return $article;
    }

    /**
     * @param array<string, mixed> $source from ExportRepository::sources()
     * @return array<string, mixed>
     */
    private static function citation(array $source): array
    {
        $work = ['@type' => self::TYPES[$source['work_type']] ?? 'CreativeWork', 'name' => (string) $source['title']];
        $authors = [];
        foreach ($source['authors'] as $author) {
            $name = trim((is_string($author['given'] ?? null) ? $author['given'] : '') . ' ' . (is_string($author['family'] ?? null) ? $author['family'] : ''));
            if ($name !== '') {
                $authors[] = ['@type' => 'Person', 'name' => $name];
            }
        }
        if ($authors !== []) {
            $work['author'] = $authors;
        }
        if ($source['year'] !== null) {
            $work['datePublished'] = (string) $source['year'];
        }
        $doi = is_string($source['doi'] ?? null) ? trim($source['doi']) : '';
        if ($doi !== '') {
            $work['identifier'] = ['@type' => 'PropertyValue', 'propertyID' => 'DOI', 'value' => $doi];
        }
        $link = \App\Public\Synthesis\PublicSynthesisPage::link($source);
        if ($link !== null) {
            $work['url'] = $link;
        }

        return $work;
    }
}
