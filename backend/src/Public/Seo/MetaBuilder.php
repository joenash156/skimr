<?php

declare(strict_types=1);

namespace App\Public\Seo;

use App\Shared\Translator;
use InvalidArgumentException;

final class MetaBuilder
{
    /** @var array<string, string> */
    private const OG_LOCALES = [
        'en' => 'en_US',
        'fr' => 'fr_FR',
        'es' => 'es_ES',
    ];

    private readonly string $siteUrl;

    public function __construct(
        private readonly Translator $translator,
        string $siteUrl,
        private readonly OgImageBuilder $ogImageBuilder,
    ) {
        $this->siteUrl = rtrim($siteUrl, '/');
    }

    /**
     * @return array{
     *     title: string,
     *     description: string,
     *     og_image: string,
     *     canonical: string,
     *     alternates: list<array{locale: string, url: string}>,
     *     og_locale: string
     * }
     */
    public function forHome(string $locale): array
    {
        if (!Translator::isSupported($locale)) {
            throw new InvalidArgumentException('Unsupported public locale.');
        }

        $paths = PublicPageMap::homePaths();

        return $this->build('public.home', $locale, $paths[$locale], $paths);
    }

    /**
     * @return array{
     *     title: string,
     *     description: string,
     *     og_image: string,
     *     canonical: string,
     *     alternates: list<array{locale: string, url: string}>,
     *     og_locale: string
     * }
     */
    public function forPage(string $pageKey, string $locale): array
    {
        if (!Translator::isSupported($locale)) {
            throw new InvalidArgumentException('Unsupported public locale.');
        }

        $paths = PublicPageMap::pagePaths($pageKey);

        return $this->build(
            'public.pages.' . $pageKey,
            $locale,
            $paths[$locale],
            $paths,
        );
    }

    /**
     * A published synthesis (F19): the same page in each interface language,
     * with the project's own title and description.
     *
     * @return array{
     *     title: string,
     *     description: string,
     *     og_image: string,
     *     canonical: string,
     *     alternates: list<array{locale: string, url: string}>,
     *     og_locale: string
     * }
     */
    public function forSynthesis(string $slug, string $locale, string $title, string $description): array
    {
        if (!Translator::isSupported($locale)) {
            throw new InvalidArgumentException('Unsupported public locale.');
        }
        $paths = [];
        foreach (Translator::SUPPORTED as $language) {
            $paths[$language] = '/' . $language . '/s/' . rawurlencode($slug);
        }

        return $this->assemble(
            self::fit($title, 60),
            self::fit($description, 155),
            $locale,
            $paths[$locale],
            $paths,
        );
    }

    /**
     * @param array<string, string> $alternatePaths
     * @return array{
     *     title: string,
     *     description: string,
     *     og_image: string,
     *     canonical: string,
     *     alternates: list<array{locale: string, url: string}>,
     *     og_locale: string
     * }
     */
    private function build(string $keyPrefix, string $locale, string $canonicalPath, array $alternatePaths): array
    {
        return $this->assemble(
            $this->translator->trans($keyPrefix . '.title', [], $locale),
            $this->translator->trans($keyPrefix . '.description', [], $locale),
            $locale,
            $canonicalPath,
            $alternatePaths,
        );
    }

    /**
     * @param array<string, string> $alternatePaths
     * @return array{
     *     title: string,
     *     description: string,
     *     og_image: string,
     *     canonical: string,
     *     alternates: list<array{locale: string, url: string}>,
     *     og_locale: string
     * }
     */
    private function assemble(string $title, string $description, string $locale, string $canonicalPath, array $alternatePaths): array
    {
        if (!str_starts_with($canonicalPath, '/') || str_starts_with($canonicalPath, '//')) {
            throw new InvalidArgumentException('Canonical paths must be local absolute paths.');
        }

        $alternatePaths['x-default'] = $alternatePaths['en']
            ?? throw new InvalidArgumentException('An English alternate URL is required.');
        $alternates = [];
        foreach ($alternatePaths as $alternateLocale => $path) {
            $alternates[] = [
                'locale' => $alternateLocale,
                'url' => $this->siteUrl . $path,
            ];
        }

        return [
            'title' => $title,
            'description' => $description,
            'og_image' => $this->ogImageBuilder->forTitle($title),
            'canonical' => $this->siteUrl . $canonicalPath,
            'alternates' => $alternates,
            'og_locale' => self::OG_LOCALES[$locale],
        ];
    }

    /** Shortens at a word boundary, with an ellipsis, to fit a title or description limit. */
    private static function fit(string $text, int $max): string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));
        if (mb_strlen($text) <= $max) {
            return $text;
        }
        $cut = mb_substr($text, 0, $max - 1);
        $space = mb_strrpos($cut, ' ');

        $cut = $space === false || $space < $max / 2 ? $cut : mb_substr($cut, 0, $space);

        return preg_replace('/[\s,;:–—-]+$/u', '', $cut) . '…';
    }
}
