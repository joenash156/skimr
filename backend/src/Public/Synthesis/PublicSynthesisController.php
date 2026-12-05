<?php

declare(strict_types=1);

namespace App\Public\Synthesis;

use App\Projects\Sharing\PublishedSynthesisRepository;
use App\Public\Seo\JsonLd;
use App\Public\Seo\MetaBuilder;
use App\Public\Seo\PublicPageMap;
use App\Shared\Exception\NotFoundException;
use App\Shared\Http\RequestAttributes;
use App\Shared\Translator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Views\Twig;

/**
 * /{lang}/s/{slug} and /sitemap-syntheses.xml (spec 5.1, 12, F19). Readable
 * logged out. A page that was taken down answers 410 Gone so search engines
 * drop it; a slug that never existed is a plain 404.
 */
final class PublicSynthesisController
{
    private const CACHE_TTL = 3600;

    private readonly string $siteUrl;

    public function __construct(
        private readonly PublicSynthesisPage $pages,
        private readonly PublishedSynthesisRepository $published,
        private readonly MetaBuilder $metaBuilder,
        private readonly JsonLd $jsonLd,
        private readonly Translator $translator,
        string $siteUrl,
    ) {
        $this->siteUrl = rtrim($siteUrl, '/');
    }

    /** @param array<string, string> $args */
    public function show(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $locale = $request->getAttribute(RequestAttributes::LOCALE);
        if (!is_string($locale) || !Translator::isSupported($locale)) {
            throw new NotFoundException();
        }
        $page = $this->pages->find(strtolower($args['slug'] ?? ''));
        if ($page === null) {
            throw new NotFoundException();
        }
        $view = Twig::fromRequest($request);
        $common = [
            'locale' => $locale,
            'csp_nonce' => $request->getAttribute(RequestAttributes::CSP_NONCE, ''),
            'page_urls' => PublicPageMap::urlsForLocale($locale),
        ];
        if ($page === false) {
            return $view->render($response->withStatus(410), 'synthesis-gone.html.twig', $common)
                ->withHeader('Content-Type', 'text/html; charset=UTF-8')
                ->withHeader('Cache-Control', 'no-cache');
        }

        $question = is_string($page['research_question']) ? trim($page['research_question']) : '';
        $description = $question !== ''
            ? $question
            : $this->translator->trans('public.synthesis.meta_description', [
                'title' => $page['title'],
                'count' => (string) count($page['sources']),
            ], $locale);
        $metadata = $this->metaBuilder->forSynthesis($page['slug'], $locale, $page['title'], $description);

        return $view->render($response, 'synthesis.html.twig', $common + [
            'metadata' => $metadata,
            'jsonld' => $this->jsonLd->forSynthesis($locale, $metadata['canonical'], $metadata['og_image'], $page),
            'synthesis' => $page,
        ])
            ->withHeader('Content-Type', 'text/html; charset=UTF-8')
            // Short, so taking a page down shows within minutes even behind a cache.
            ->withHeader('Cache-Control', 'public, max-age=300');
    }

    /**
     * Only pages that are live now, each in the three interface languages with
     * hreflang alternates. Built on request (one small query) and cached by
     * browsers and crawlers for an hour, like the other sitemaps.
     */
    public function sitemap(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $lines = [
            '<?xml version="1.0" encoding="UTF-8"?>',
            '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:xhtml="http://www.w3.org/1999/xhtml">',
        ];
        foreach ($this->published->allPublished() as $row) {
            $alternates = [];
            foreach (Translator::SUPPORTED as $locale) {
                $alternates[$locale] = $this->siteUrl . '/' . $locale . '/s/' . rawurlencode($row['slug']);
            }
            $alternates['x-default'] = $alternates['en'];
            $lastModified = (new \DateTimeImmutable($row['published_at'], new \DateTimeZone('UTC')))->format('Y-m-d');
            foreach (Translator::SUPPORTED as $locale) {
                $lines[] = '  <url>';
                $lines[] = '    <loc>' . self::xml($alternates[$locale]) . '</loc>';
                $lines[] = '    <lastmod>' . $lastModified . '</lastmod>';
                foreach ($alternates as $language => $url) {
                    $lines[] = '    <xhtml:link rel="alternate" hreflang="' . $language . '" href="' . self::xml($url) . '" />';
                }
                $lines[] = '  </url>';
            }
        }
        $lines[] = '</urlset>';
        $lines[] = '';
        $response->getBody()->write(implode("\n", $lines));

        return $response
            ->withHeader('Content-Type', 'application/xml; charset=UTF-8')
            ->withHeader('Cache-Control', 'public, max-age=' . self::CACHE_TTL);
    }

    private static function xml(string $value): string
    {
        return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}
