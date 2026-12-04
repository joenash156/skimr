<?php

declare(strict_types=1);

namespace App\Tests\Sources;

use App\Ai\AiServiceClient;
use App\Media\CloudinaryService;
use App\Shared\Clock\FrozenClock;
use App\Shared\Clock\Clock;
use App\Tests\P2DatabaseTestCase;
use App\Tests\Support\FakePsr18Client;
use App\Users\User;
use Cloudinary\Cloudinary;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Slim\Psr7\UploadedFile;

final class SourceEndpointsTest extends P2DatabaseTestCase
{
    private MockHandler $aiHandler;
    private FakePsr18Client $cloudHttp;

    protected function setUp(): void
    {
        $this->aiHandler = new MockHandler();
        $this->cloudHttp = new FakePsr18Client([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'public_id' => 'skimr-test/sources/user/source/file.pdf',
                'bytes' => filesize(__DIR__ . '/../Fixtures/minimal.pdf'),
                'format' => 'pdf',
                'resource_type' => 'raw',
            ], JSON_THROW_ON_ERROR)),
        ]);
        parent::setUp();
    }

    public function testPdfUploadCreatesPrivateSourceAndJobThenAppliesExtractionResult(): void
    {
        $user = $this->createUser();
        $project = $this->createProject($user);
        $this->aiHandler->append($this->jsonResponse(202, ['job_id' => 'remote-job-1']));
        $uploaded = $this->upload($user, $project['id']);
        self::assertSame(201, $uploaded->getStatusCode(), (string) $uploaded->getBody());
        $data = self::json($uploaded)['data'];
        self::assertSame('processing', $data['source']['status']);
        self::assertSame('running', $data['job']['status']);
        self::assertSame($project['id'], $data['source']['project_id']);

        $text = 'The study found that cost was the main barrier.';
        $this->aiHandler->append($this->jsonResponse(200, [
            'status' => 'succeeded',
            'progress' => 100,
            'result' => [
                'status' => 'ready',
                'error_code' => null,
                'metadata' => [
                    'title' => 'AI adoption among SMEs',
                    'authors' => [['given' => 'Ama', 'family' => 'Mensah']],
                    'year' => 2024,
                    'work_type' => 'journal_article',
                    'language' => 'en',
                    'page_count' => 1,
                ],
                'ocr' => ['used' => false, 'mean_confidence' => null, 'pages' => []],
                'sections' => [['kind' => 'abstract', 'heading' => 'Abstract', 'page_start' => 1, 'page_end' => 1, 'ordinal' => 0]],
                'chunks' => [[
                    'ordinal' => 0,
                    'section_kind' => 'abstract',
                    'page' => 1,
                    'text' => $text,
                    'embedding' => array_fill(0, 384, 0.01),
                ]],
                'references' => [['raw_text' => 'Mensah, A. (2021). Research methods.', 'doi' => null, 'title' => 'Research methods', 'year' => 2021]],
                'methods' => null,
                'findings' => [[
                    'text' => 'Cost was the main barrier.',
                    'chunk_ordinal' => 0,
                    'quote' => 'cost was the main barrier',
                    'kind' => 'key_finding',
                ]],
                'dropped_count' => 0,
            ],
            'usage' => [],
        ]));

        $job = $this->callAs($user, 'GET', '/api/v1/jobs/' . $data['job']['id']);
        self::assertSame(200, $job->getStatusCode(), (string) $job->getBody());
        self::assertSame('succeeded', self::json($job)['data']['status']);
        $source = $this->callAs($user, 'GET', '/api/v1/projects/' . $project['id'] . '/sources/' . $data['source']['id']);
        self::assertSame('ready', self::json($source)['data']['status']);
        self::assertSame('AI adoption among SMEs', self::json($source)['data']['title']);
        self::assertSame(1, (int) $this->db()->fetchOne('SELECT COUNT(*) FROM source_sections'));
        self::assertSame(1, (int) $this->db()->fetchOne('SELECT COUNT(*) FROM source_references'));
        self::assertSame(1, (int) $this->db()->fetchOne('SELECT COUNT(*) FROM source_chunks'));
        self::assertSame(1, (int) $this->db()->fetchOne('SELECT COUNT(*) FROM findings'));
    }

    public function testPdfUploadRejectsInvalidContentAndDuplicateFiles(): void
    {
        $user = $this->createUser();
        $project = $this->createProject($user);
        $invalid = $this->upload($user, $project['id'], __DIR__ . '/../Fixtures/not-a-pdf.txt', 'renamed.pdf');
        self::assertSame(422, $invalid->getStatusCode());

        $this->aiHandler->append($this->jsonResponse(202, ['job_id' => 'remote-job-2']));
        self::assertSame(201, $this->upload($user, $project['id'])->getStatusCode());
        $duplicate = $this->upload($user, $project['id']);
        self::assertSame(409, $duplicate->getStatusCode());
        self::assertSame('DUPLICATE_SOURCE', self::json($duplicate)['error']['code']);
    }

    public function testPdfQuotaAndProjectPrivacyAreEnforced(): void
    {
        $owner = $this->createUser();
        $other = $this->createUser();
        $project = $this->createProject($owner);

        for ($ordinal = 0; $ordinal < 30; $ordinal++) {
            $this->db()->insert('sources', [
                'uuid' => \Ramsey\Uuid\Uuid::uuid4()->toString(),
                'project_id' => $this->db()->fetchOne('SELECT id FROM projects WHERE uuid = ?', [$project['id']]),
                'added_by' => $owner->id,
                'source_type' => 'pdf',
                'work_type' => 'other',
                'title' => 'Existing source ' . $ordinal,
                'language' => 'en',
                'status' => 'ready',
            ]);
        }

        $limited = $this->upload($owner, $project['id']);
        self::assertSame(429, $limited->getStatusCode());
        self::assertSame('QUOTA_EXCEEDED', self::json($limited)['error']['code']);

        $private = $this->callAs($other, 'GET', '/api/v1/projects/' . $project['id'] . '/sources');
        self::assertSame(404, $private->getStatusCode());
    }

    public function testUsageEndpointReportsCurrentSourceAndStorageTotals(): void
    {
        $user = $this->createUser();
        $project = $this->createProject($user);
        $this->aiHandler->append($this->jsonResponse(202, ['job_id' => 'remote-job-3']));
        self::assertSame(201, $this->upload($user, $project['id'])->getStatusCode());

        $response = $this->callAs($user, 'GET', '/api/v1/me/usage');
        self::assertSame(200, $response->getStatusCode());
        $usage = self::json($response)['data'];
        self::assertSame(1, $usage['sources']['used']);
        self::assertSame(100, $usage['sources']['limit']);
        self::assertSame(filesize(__DIR__ . '/../Fixtures/minimal.pdf'), $usage['storage_bytes']['used']);
        self::assertSame(40, $usage['ai_requests']['limit']);
        self::assertSame('2026-12-05T00:00:00+00:00', $usage['resets_at']);
    }

    /** @return array<string, mixed> */
    protected function p2Overrides(): array
    {
        $clock = new FrozenClock(self::NOW);
        $stack = HandlerStack::create($this->aiHandler);
        return [
            Clock::class => $clock,
            AiServiceClient::class => new AiServiceClient(
                new Client(['base_uri' => 'https://ai.test/', 'handler' => $stack, 'timeout' => 20]),
                $clock,
                'local-test-secret',
            ),
            CloudinaryService::class => (function () use ($clock): CloudinaryService {
                $cloudinary = new Cloudinary('cloudinary://test_key:test_secret@test_cloud');
                $cloudinary->setHttpClient($this->cloudHttp);

                return new CloudinaryService($cloudinary, $clock, 'skimr-test');
            })(),
        ];
    }

    private function upload(
        User $user,
        string $projectUuid,
        ?string $path = null,
        string $filename = 'sample.pdf',
    ): \Psr\Http\Message\ResponseInterface {
        $path ??= __DIR__ . '/../Fixtures/minimal.pdf';
        $size = filesize($path);
        self::assertIsInt($size);
        $uploadedFile = new UploadedFile($path, $filename, 'application/pdf', $size);
        $request = $this->buildRequest(
            'POST',
            '/api/v1/projects/' . $projectUuid . '/sources',
            ['Authorization' => $this->bearer($user)],
        )->withParsedBody(['type' => 'pdf'])->withUploadedFiles(['file' => $uploadedFile]);

        return $this->app()->handle($request);
    }

    /** @param array<string, mixed> $body */
    private function jsonResponse(int $status, array $body): Response
    {
        return new Response($status, ['Content-Type' => 'application/json'], json_encode($body, JSON_THROW_ON_ERROR));
    }
}
