<?php

declare(strict_types=1);

namespace App\Tests\Projects;

use App\Demo\DemoProject;
use App\Media\CloudinaryService;
use App\Public\Synthesis\ShortQuote;
use App\Security\Audit\AuditEvent;
use App\Shared\Clock\FrozenClock;
use App\Shared\Mail\Mailer;
use App\Tests\P2DatabaseTestCase;
use App\Tests\Support\SpyMailer;
use App\Users\User;
use Cloudinary\Cloudinary;
use DOMDocument;
use DOMXPath;
use Ramsey\Uuid\Uuid;

/** Publishing a synthesis as a public page (R5, F19), on the real demo project. */
final class PublishingTest extends P2DatabaseTestCase
{
    private SpyMailer $mail;

    protected function setUp(): void
    {
        $this->mail = new SpyMailer();
        parent::setUp();
        foreach (['interpretation_support', 'synthesis_items', 'syntheses', 'theme_sources', 'themes', 'citation_edges', 'ai_cache'] as $table) {
            $this->db()->executeStatement('DELETE FROM ' . $table);
        }
    }

    protected function p2Overrides(): array
    {
        return [
            Mailer::class => $this->mail,
            CloudinaryService::class => new CloudinaryService(new Cloudinary('cloudinary://test_key:test_secret@test_cloud'), new FrozenClock(self::NOW), 'skimr-test'),
        ];
    }

    public function testTheOwnerPublishesAndAnyoneCanReadThePageLoggedOut(): void
    {
        $owner = $this->createUser(['first_name' => 'Ama', 'last_name' => 'Mensah']);
        [$project, $synthesis] = $this->demo($owner);

        $response = $this->publish($owner, $project, $synthesis);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $data = self::json($response)['data'];
        self::assertTrue($data['is_public']);
        self::assertMatchesRegularExpression('~^http://localhost/en/s/ai-adoption-in-ghanaian-smes-[0-9a-f]{8}$~', $data['public_url']);
        self::assertSame($data['public_url'], self::json($this->callAs($owner, 'GET', $this->synthesisPath($project, $synthesis)))['data']['public_url']);
        $audit = $this->auditRows(AuditEvent::SYNTHESIS_PUBLISHED);
        self::assertCount(1, $audit);
        self::assertSame($synthesis, $audit[0]['target_id']);

        // Publishing again is harmless: same link, no second audit row.
        self::assertSame($data['public_url'], self::json($this->publish($owner, $project, $synthesis))['data']['public_url']);
        self::assertCount(1, $this->auditRows(AuditEvent::SYNTHESIS_PUBLISHED));

        $path = (string) parse_url($data['public_url'], PHP_URL_PATH);
        $page = $this->request('GET', $path);
        self::assertSame(200, $page->getStatusCode());
        $html = (string) $page->getBody();
        $xpath = self::xpath($html);
        self::assertSame('AI adoption in Ghanaian SMEs', trim((string) $xpath->evaluate('string(//h1)')));
        self::assertSame(1, self::nodes($xpath, '//h1')->length);
        self::assertStringContainsString('<link rel="canonical" href="' . $data['public_url'] . '">', $html);
        self::assertStringContainsString('hreflang="fr" href="http://localhost/fr/s/', $html);
        self::assertStringContainsString('hreflang="x-default" href="http://localhost/en/s/', $html);
        self::assertStringContainsString('<meta property="og:type" content="article">', $html);
        self::assertStringContainsString('By Ama Mensah', $html);
        self::assertSame(1, self::nodes($xpath, '//nav[contains(@class, "breadcrumb")]')->length);

        $quotes = self::nodes($xpath, '//blockquote[contains(@class, "synthesis-finding__quote")]/p');
        self::assertGreaterThan(0, $quotes->length);
        foreach ($quotes as $quote) {
            $sentences = preg_split('/(?<=[.!?])\s+(?=\p{Lu})/u', trim($quote->textContent, '“” …')) ?: [];
            self::assertLessThanOrEqual(2, count($sentences), 'short quotes only: ' . $quote->textContent);
        }
        $links = self::nodes($xpath, '//blockquote//a[@href]');
        self::assertGreaterThan(0, $links->length, 'quotes link to the original source');
        foreach ($links as $link) {
            self::assertMatchesRegularExpression('~^https?://~', (string) $link->attributes?->getNamedItem('href')?->nodeValue);
        }
        self::assertGreaterThan(0, self::nodes($xpath, '//aside[contains(@class, "synthesis-interpretation")]')->length);
        self::assertGreaterThan(0, self::nodes($xpath, '//section[contains(@class, "synthesis__references")]//li')->length);

        preg_match('~<script type="application/ld\+json">(.+?)</script>~s', $html, $match);
        $graph = json_decode($match[1] ?? '', true, 64, JSON_THROW_ON_ERROR)['@graph'];
        $types = array_column($graph, '@type');
        self::assertContains('Article', $types);
        self::assertContains('BreadcrumbList', $types);
        $article = $graph[array_search('Article', $types, true)];
        self::assertSame('AI adoption in Ghanaian SMEs', $article['headline']);
        self::assertSame('2026-12-04T01:00:00+00:00', $article['datePublished']);
        self::assertNotEmpty($article['citation']);
        self::assertContains('ScholarlyArticle', array_column($article['citation'], '@type'));

        // The same page in French: French interface and canonical, the synthesis in its own language.
        $french = $this->request('GET', str_replace('/en/', '/fr/', $path));
        self::assertSame(200, $french->getStatusCode());
        self::assertStringContainsString('<html lang="fr">', (string) $french->getBody());
        self::assertStringContainsString('<link rel="canonical" href="http://localhost/fr/s/', (string) $french->getBody());
        self::assertStringContainsString('Interprétation de l’IA', (string) $french->getBody());
    }

    public function testUnpublishingAnswers410AndPublishingAgainBringsTheSameLinkBack(): void
    {
        $owner = $this->createUser();
        [$project, $synthesis] = $this->demo($owner);
        $url = self::json($this->publish($owner, $project, $synthesis))['data']['public_url'];
        $path = (string) parse_url($url, PHP_URL_PATH);

        $response = $this->callAs($owner, 'DELETE', $this->synthesisPath($project, $synthesis) . '/publish');
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        self::assertFalse(self::json($response)['data']['is_public']);
        self::assertNull(self::json($response)['data']['public_url']);
        self::assertCount(1, $this->auditRows(AuditEvent::SYNTHESIS_UNPUBLISHED));

        $gone = $this->request('GET', $path);
        self::assertSame(410, $gone->getStatusCode());
        self::assertStringContainsString('This synthesis is no longer public', (string) $gone->getBody());
        self::assertStringNotContainsString('AI adoption in Ghanaian SMEs', (string) $gone->getBody());
        self::assertStringNotContainsString('<link rel="canonical"', (string) $gone->getBody());
        self::assertSame(404, $this->request('GET', '/en/s/never-published-0000')->getStatusCode());

        self::assertSame($url, self::json($this->publish($owner, $project, $synthesis))['data']['public_url']);
        self::assertSame(200, $this->request('GET', $path)->getStatusCode());
    }

    public function testPublishingAnotherVersionMovesTheSameLinkToIt(): void
    {
        $owner = $this->createUser();
        [$project, $first] = $this->demo($owner);
        $url = self::json($this->publish($owner, $project, $first))['data']['public_url'];
        $second = Uuid::uuid4()->toString();
        $this->db()->executeStatement(
            "INSERT INTO syntheses (uuid, project_id, version, language, created_at) SELECT ?, project_id, version + 1, language, '2026-12-04 00:30:00.000' FROM syntheses WHERE uuid = ?",
            [$second, $first],
        );

        self::assertSame($url, self::json($this->publish($owner, $project, $second))['data']['public_url']);
        $old = self::json($this->callAs($owner, 'GET', $this->synthesisPath($project, $first)))['data'];
        self::assertFalse($old['is_public']);
        self::assertNull($old['public_url']);
        self::assertSame(1, (int) $this->db()->fetchOne('SELECT COUNT(*) FROM syntheses WHERE is_public = 1'));
    }

    public function testOnlyTheOwnerPublishes(): void
    {
        $owner = $this->createUser();
        $editor = $this->createUser(['email' => 'efua@example.com']);
        $stranger = $this->createUser(['email' => 'kojo@example.com']);
        [$project, $synthesis] = $this->demo($owner);
        $this->callAs($owner, 'POST', '/api/v1/projects/' . $project . '/members', ['email' => 'efua@example.com', 'role' => 'editor']);
        self::assertSame(200, $this->callAs($editor, 'POST', '/api/v1/invites/accept', ['token' => $this->mail->lastToken('project_invite')])->getStatusCode());

        foreach ([$editor, $stranger] as $user) {
            self::assertSame(404, $this->publish($user, $project, $synthesis)->getStatusCode());
            self::assertSame(404, $this->callAs($user, 'DELETE', $this->synthesisPath($project, $synthesis) . '/publish')->getStatusCode());
        }
        self::assertSame(404, $this->publish($owner, $project, Uuid::uuid4()->toString())->getStatusCode());
        self::assertSame(401, $this->request('POST', $this->synthesisPath($project, $synthesis) . '/publish')->getStatusCode());
        self::assertSame(0, (int) $this->db()->fetchOne('SELECT COUNT(*) FROM syntheses WHERE is_public = 1'));
    }

    public function testTheSynthesesSitemapListsOnlyLivePages(): void
    {
        $owner = $this->createUser();
        [$project, $synthesis] = $this->demo($owner);

        $index = (string) $this->request('GET', '/sitemap.xml')->getBody();
        self::assertStringContainsString('<loc>http://localhost/sitemap-syntheses.xml</loc>', $index);

        $empty = $this->request('GET', '/sitemap-syntheses.xml');
        self::assertSame(200, $empty->getStatusCode());
        self::assertSame('public, max-age=3600', $empty->getHeaderLine('Cache-Control'));
        self::assertStringNotContainsString('<url>', (string) $empty->getBody());

        $url = self::json($this->publish($owner, $project, $synthesis))['data']['public_url'];
        $document = new DOMDocument();
        self::assertTrue($document->loadXML((string) $this->request('GET', '/sitemap-syntheses.xml')->getBody()));
        $locations = array_map(static fn ($node): string => $node->textContent, iterator_to_array($document->getElementsByTagNameNS('http://www.sitemaps.org/schemas/sitemap/0.9', 'loc')));
        self::assertCount(3, $locations);
        self::assertContains($url, $locations);
        self::assertContains(str_replace('/en/', '/es/', $url), $locations);
        self::assertSame('2026-12-04', $document->getElementsByTagNameNS('http://www.sitemaps.org/schemas/sitemap/0.9', 'lastmod')->item(0)?->textContent);
        self::assertCount(12, $document->getElementsByTagNameNS('http://www.w3.org/1999/xhtml', 'link'));

        $this->callAs($owner, 'DELETE', $this->synthesisPath($project, $synthesis) . '/publish');
        self::assertStringNotContainsString('<url>', (string) $this->request('GET', '/sitemap-syntheses.xml')->getBody());
    }

    public function testADeletedProjectsPageIsGone(): void
    {
        $owner = $this->createUser();
        [$project, $synthesis] = $this->demo($owner);
        $path = (string) parse_url(self::json($this->publish($owner, $project, $synthesis))['data']['public_url'], PHP_URL_PATH);

        self::assertSame(204, $this->callAs($owner, 'DELETE', '/api/v1/projects/' . $project)->getStatusCode());
        self::assertSame(410, $this->request('GET', $path)->getStatusCode());
        self::assertStringNotContainsString('<url>', (string) $this->request('GET', '/sitemap-syntheses.xml')->getBody());
    }

    public function testShortQuotesKeepAtMostTwoSentences(): void
    {
        self::assertSame('One. Two?', ShortQuote::of('One. Two?'));
        self::assertSame('Adoption rose. Costs fell. …', ShortQuote::of("Adoption rose.  Costs fell. Training lagged.\nOther text."));
        self::assertSame('Firms used 3.5 tools on average. Most were free. …', ShortQuote::of('Firms used 3.5 tools on average. Most were free. Few paid.'));
        $long = ShortQuote::of(str_repeat('word ', 200));
        self::assertLessThanOrEqual(ShortQuote::MAX_LENGTH + 2, mb_strlen($long));
        self::assertStringEndsWith(' …', $long);
    }

    /** @return array{0: string, 1: string} project uuid, latest synthesis uuid */
    private function demo(User $owner): array
    {
        $project = $this->service(DemoProject::class)->import($owner, DemoProject::readFixture());
        $versions = self::json($this->callAs($owner, 'GET', '/api/v1/projects/' . $project . '/syntheses'))['data']['versions'];
        self::assertNotEmpty($versions);

        return [$project, $versions[0]['id']];
    }

    private function publish(User $user, string $project, string $synthesis): \Psr\Http\Message\ResponseInterface
    {
        return $this->callAs($user, 'POST', $this->synthesisPath($project, $synthesis) . '/publish');
    }

    private function synthesisPath(string $project, string $synthesis): string
    {
        return '/api/v1/projects/' . $project . '/syntheses/' . $synthesis;
    }

    /** @return \DOMNodeList<\DOMNode> */
    private static function nodes(DOMXPath $xpath, string $expression): \DOMNodeList
    {
        $nodes = $xpath->query($expression);

        return $nodes === false ? self::fail('Bad XPath: ' . $expression) : $nodes;
    }

    private static function xpath(string $html): DOMXPath
    {
        $document = new DOMDocument();
        libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="UTF-8">' . $html);
        libxml_clear_errors();

        return new DOMXPath($document);
    }
}
