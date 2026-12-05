<?php

declare(strict_types=1);

namespace App\Tests\Export;

use App\Demo\DemoProject;
use App\Export\CitationFormatter;
use App\Media\CloudinaryService;
use App\Shared\Clock\FrozenClock;
use App\Tests\P2DatabaseTestCase;
use Cloudinary\Cloudinary;

/** Word, BibTeX and RIS downloads (R5, F17), built from the real demo project. */
final class ExportEndpointTest extends P2DatabaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        foreach (['interpretation_support', 'synthesis_items', 'syntheses', 'theme_sources', 'themes', 'citation_edges', 'ai_cache'] as $table) {
            $this->db()->executeStatement('DELETE FROM ' . $table);
        }
    }

    protected function p2Overrides(): array
    {
        return [CloudinaryService::class => new CloudinaryService(new Cloudinary('cloudinary://test_key:test_secret@test_cloud'), new FrozenClock(self::NOW), 'skimr-test')];
    }

    public function testTheSynthesisDownloadsAsAWordDocumentWithShadedInterpretationsAndReferences(): void
    {
        $user = $this->createUser();
        $project = $this->service(DemoProject::class)->import($user, DemoProject::readFixture());

        $response = $this->callAs($user, 'GET', '/api/v1/projects/' . $project . '/export?format=docx&style=apa7');
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        self::assertStringStartsWith('application/vnd.openxmlformats-officedocument.wordprocessingml.document', $response->getHeaderLine('Content-Type'));
        self::assertStringContainsString('filename="ai-adoption-in-ghanaian-smes-synthesis.docx"', $response->getHeaderLine('Content-Disposition'));
        self::assertSame('no-store', $response->getHeaderLine('Cache-Control'));

        $xml = self::documentXml((string) $response->getBody());
        self::assertStringContainsString('AI adoption in Ghanaian SMEs', $xml);
        self::assertStringContainsString('AI interpretation', $xml);
        self::assertStringContainsString('EEF2FF', $xml, 'interpretations are shaded');
        self::assertStringContainsString('Based on findings', $xml);
        self::assertStringContainsString('References', $xml);
        self::assertMatchesRegularExpression('/\(\p{L}[^()]*, \d{4}(, p\. \d+)?\)/u', strip_tags($xml), 'findings carry an APA in-text citation');
    }

    public function testBibtexAndRisListEveryUsableSource(): void
    {
        $user = $this->createUser();
        $project = $this->service(DemoProject::class)->import($user, DemoProject::readFixture());

        $bib = $this->callAs($user, 'GET', '/api/v1/projects/' . $project . '/export?format=bibtex');
        self::assertSame(200, $bib->getStatusCode());
        self::assertStringContainsString('.bib"', $bib->getHeaderLine('Content-Disposition'));
        $body = (string) $bib->getBody();
        self::assertSame(6, preg_match_all('/^@\w+\{/m', $body));
        self::assertStringContainsString('doi = {', $body);
        self::assertSame(substr_count($body, '{'), substr_count($body, '}'), 'braces balance');

        $ris = (string) $this->callAs($user, 'GET', '/api/v1/projects/' . $project . '/export?format=ris')->getBody();
        self::assertSame(6, substr_count($ris, 'TY  - '));
        self::assertSame(6, substr_count($ris, 'ER  - '));
        self::assertStringContainsString("\r\n", $ris);
    }

    public function testCitationStylesFormatJournalArticlesAndWebPages(): void
    {
        $formatter = new CitationFormatter();
        $article = [
            'title' => 'Cost barriers to AI in SMEs', 'authors' => [['given' => 'Ama Kofi', 'family' => 'Mensah'], ['given' => 'Kwame', 'family' => 'Boateng']],
            'year' => 2024, 'venue' => 'Journal of African Business', 'publisher' => null, 'page_range' => '10-25', 'doi' => '10.1/abc',
            'url' => null, 'accessed_at' => null, 'work_type' => 'journal_article',
        ];
        self::assertSame('Mensah, A. K., & Boateng, K. (2024). Cost barriers to AI in SMEs. Journal of African Business, 10-25. https://doi.org/10.1/abc', $formatter->referenceText($article, 'apa7'));
        self::assertSame('Mensah, Ama Kofi, and Kwame Boateng. “Cost barriers to AI in SMEs.” Journal of African Business, 2024, pp. 10-25. doi.org/10.1/abc.', $formatter->referenceText($article, 'mla9'));
        self::assertSame('Mensah, A.K. and Boateng, K. (2024) ‘Cost barriers to AI in SMEs’, Journal of African Business, pp. 10-25. doi:10.1/abc.', $formatter->referenceText($article, 'harvard'));
        self::assertSame('(Mensah & Boateng, 2024, p. 12)', $formatter->inText($article, 'apa7', 12));
        self::assertSame('(Mensah and Boateng 12)', $formatter->inText($article, 'mla9', 12));

        $page = ['title' => 'SME digital survey', 'authors' => [], 'year' => 2025, 'venue' => 'Ghana Statistical Service', 'publisher' => null,
            'page_range' => null, 'doi' => null, 'url' => 'https://example.org/survey', 'accessed_at' => '2026-12-01 10:00:00', 'work_type' => 'web_page'];
        self::assertStringContainsString('Retrieved December 1, 2026, from https://example.org/survey', $formatter->referenceText($page, 'apa7'));
        self::assertStringContainsString('Accessed 1 Dec. 2026.', $formatter->referenceText($page, 'mla9'));
        self::assertStringContainsString('Available at: https://example.org/survey (Accessed: 1 December 2026).', $formatter->referenceText($page, 'harvard'));
    }

    public function testWordNeedsASynthesisAndBadRequestsAreRefused(): void
    {
        $user = $this->createUser();
        $empty = $this->createProject($user)['id'];
        self::assertSame('NO_SOURCES', self::json($this->callAs($user, 'GET', '/api/v1/projects/' . $empty . '/export?format=ris'))['error']['code']);
        self::assertSame(422, $this->callAs($user, 'GET', '/api/v1/projects/' . $empty . '/export?format=pdf')->getStatusCode());
        self::assertSame(422, $this->callAs($user, 'GET', '/api/v1/projects/' . $empty . '/export?format=ris&style=chicago')->getStatusCode());

        $project = $this->service(DemoProject::class)->import($user, DemoProject::readFixture());
        $this->db()->executeStatement('DELETE FROM syntheses');
        $response = $this->callAs($user, 'GET', '/api/v1/projects/' . $project . '/export?format=docx');
        self::assertSame(409, $response->getStatusCode());
        self::assertSame('SYNTHESIS_REQUIRED', self::json($response)['error']['code']);

        self::assertSame(404, $this->callAs($this->createUser(), 'GET', '/api/v1/projects/' . $project . '/export?format=ris')->getStatusCode());
    }

    private static function documentXml(string $docx): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'docx');
        file_put_contents($path, $docx);
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($path) === true, 'the download is a valid .docx (zip)');
        $xml = (string) $zip->getFromName('word/document.xml');
        $zip->close();
        unlink($path);

        return $xml;
    }
}
