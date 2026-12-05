<?php

declare(strict_types=1);

namespace App\Tests\Discovery;

use App\Ai\AiServiceClient;
use App\Discovery\PaperDatabase;
use App\Media\CloudinaryService;
use App\Shared\Clock\Clock;
use App\Shared\Clock\FrozenClock;
use App\Tests\P2DatabaseTestCase;
use App\Users\User;
use Cloudinary\Cloudinary;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;
use Ramsey\Uuid\Uuid;

/** Links, pasted text, Find sources, suggestions, citation chasing and the citation map (R3). */
final class DiscoveryEndpointsTest extends P2DatabaseTestCase
{
    private MockHandler $ai;
    /** @var list<RequestInterface> */
    private array $sent = [];
    private FakeScholarly $scholarly;

    protected function setUp(): void
    {
        $this->ai = new MockHandler();
        $this->scholarly = new FakeScholarly();
        parent::setUp();
        foreach (['citation_edges', 'ai_cache', 'theme_sources', 'themes'] as $table) {
            $this->db()->executeStatement('DELETE FROM ' . $table);
        }
    }

    protected function p2Overrides(): array
    {
        $clock = new FrozenClock(self::NOW);
        $stack = HandlerStack::create($this->ai);
        $stack->push(function (callable $handler) {
            return function (RequestInterface $request, array $options) use ($handler) {
                $this->sent[] = $request;

                return $handler($request, $options);
            };
        });

        return [
            Clock::class => $clock,
            AiServiceClient::class => new AiServiceClient(
                new Client(['base_uri' => 'https://ai.test/', 'handler' => $stack, 'timeout' => 20]),
                $clock,
                'local-test-secret',
            ),
            CloudinaryService::class => new CloudinaryService(new Cloudinary('cloudinary://test_key:test_secret@test_cloud'), $clock, 'skimr-test'),
            PaperDatabase::class => $this->scholarly,
        ];
    }

    public function testALinkIsQueuedWithSignedUploadParamsAndKeepsThePdfItLedTo(): void
    {
        $user = $this->createUser();
        $project = $this->createProject($user)['id'];
        $this->ai->append($this->aiResponse(202, ['job_id' => 'remote-link']));

        $response = $this->callAs($user, 'POST', '/api/v1/projects/' . $project . '/sources', ['type' => 'url', 'url' => 'doi:10.1234/ABCD.5678']);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $data = self::json($response)['data'];
        self::assertSame('url', $data['source']['source_type']);
        self::assertSame('processing', $data['source']['status']);

        $sent = $this->sentPayload(0);
        self::assertSame('extract_source', $sent['type']);
        $input = $sent['payload']['input'];
        self::assertSame('url', $input['kind']);
        self::assertSame('https://doi.org/10.1234/ABCD.5678', $input['url']);
        self::assertSame('https://api.cloudinary.com/v1_1/test_cloud/raw/upload', $input['upload_params']['url']);
        self::assertStringEndsWith('/' . $data['source']['id'] . '/file', $input['upload_params']['fields']['public_id']);
        self::assertSame('sources_private', $input['upload_params']['fields']['upload_preset']);
        self::assertArrayNotHasKey('api_secret', $input['upload_params']['fields']);

        // The same link twice is a duplicate; something that isn't a link is a 422.
        self::assertSame(409, $this->callAs($user, 'POST', '/api/v1/projects/' . $project . '/sources', ['type' => 'url', 'url' => 'https://doi.org/10.1234/ABCD.5678'])->getStatusCode());
        self::assertSame(422, $this->callAs($user, 'POST', '/api/v1/projects/' . $project . '/sources', ['type' => 'url', 'url' => 'javascript:alert(1)'])->getStatusCode());

        $publicId = $input['upload_params']['fields']['public_id'] . '.pdf';
        $this->ai->append($this->aiResponse(200, [
            'status' => 'succeeded',
            'progress' => 100,
            'usage' => [],
            'result' => [
                'status' => 'ready',
                'resolved_kind' => 'pdf',
                'uploaded_public_id' => $publicId,
                'metadata' => ['title' => 'Cost barriers to AI', 'abstract' => str_repeat('Long abstract. ', 20)],
                'chunks' => [],
                'sections' => [],
                'references' => [],
                'findings' => [],
                'methods_status' => 'not_found',
            ],
        ]));
        self::assertSame('succeeded', self::json($this->callAs($user, 'GET', '/api/v1/jobs/' . $data['job']['id']))['data']['status']);

        $source = self::json($this->callAs($user, 'GET', '/api/v1/projects/' . $project . '/sources/' . $data['source']['id']))['data'];
        self::assertSame('ready', $source['status']);
        self::assertSame('Cost barriers to AI', $source['title']);
        self::assertGreaterThan(100, mb_strlen((string) $this->db()->fetchOne('SELECT abstract FROM sources WHERE uuid = ?', [$source['id']])), 'abstracts are no longer cut to 20 characters');
        $files = self::json($this->callAs($user, 'GET', '/api/v1/projects/' . $project . '/sources/' . $source['id'] . '/files'))['data'];
        self::assertSame('pdf', $files[0]['kind']);
    }

    public function testPastedTextIsSentWithItsCitationAndLongTextIsRefused(): void
    {
        $user = $this->createUser();
        $project = $this->createProject($user)['id'];
        $this->ai->append($this->aiResponse(202, ['job_id' => 'remote-text']));

        $response = $this->callAs($user, 'POST', '/api/v1/projects/' . $project . '/sources', [
            'type' => 'text',
            'title' => 'Lecture notes on SME finance',
            'text' => 'Small firms borrow at higher rates.',
            'authors' => [['given' => 'Ama', 'family' => 'Mensah']],
            'year' => 2023,
            'publisher' => 'University of Ghana',
            'url' => '',
        ]);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $input = $this->sentPayload(0)['payload']['input'];
        self::assertSame('text', $input['kind']);
        self::assertSame('Small firms borrow at higher rates.', $input['text']);
        self::assertEquals(['authors' => [['given' => 'Ama', 'family' => 'Mensah']], 'year' => 2023, 'publisher' => 'University of Ghana', 'url' => null], $input['citation']);

        $tooLong = $this->callAs($user, 'POST', '/api/v1/projects/' . $project . '/sources', ['type' => 'text', 'title' => 'Long', 'text' => str_repeat('a', 50001)]);
        self::assertSame(422, $tooLong->getStatusCode());
        self::assertArrayHasKey('text', self::json($tooLong)['error']['fields']);
    }

    public function testDiscoverRanksByTheResearchQuestionAndAddsAFoundWork(): void
    {
        $user = $this->createUser();
        $project = $this->projectWithQuestion($user);
        // Query vector first, then one per work: the second work is the closer match.
        $this->ai->append($this->aiResponse(200, ['vectors' => [self::vector(1), self::vector(5), self::vector(1)]]));

        $response = $this->callAs($user, 'GET', '/api/v1/discover?q=' . rawurlencode('ai adoption') . '&project_id=' . $project);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $body = self::json($response);
        self::assertSame(['W2', 'W1'], array_column($body['data'], 'openalex_id'));
        self::assertGreaterThan($body['data'][1]['relevance'], $body['data'][0]['relevance']);
        self::assertSame('Cost barriers to AI in SMEs: a survey', $body['data'][0]['title']);
        self::assertTrue($body['data'][0]['open_access']);
        self::assertSame(2, $body['meta']['total']);

        $this->ai->append($this->aiResponse(202, ['job_id' => 'remote-found']));
        $added = $this->callAs($user, 'POST', '/api/v1/projects/' . $project . '/discover/add', ['openalex_id' => 'W2']);
        self::assertSame(201, $added->getStatusCode(), (string) $added->getBody());
        $source = self::json($added)['data']['source'];
        self::assertSame('discovered', $source['source_type']);
        self::assertSame('journal_article', $source['work_type']);
        $input = $this->sentPayload(0)['payload']['input'];
        self::assertSame('discovered', $input['kind']);
        self::assertSame('https://example.org/w2.pdf', $input['pdf_url']);
        self::assertSame('https://openalex.org/W2', $input['work']['id']);

        self::assertSame(409, $this->callAs($user, 'POST', '/api/v1/projects/' . $project . '/discover/add', ['openalex_id' => 'W2'])->getStatusCode());
        self::assertSame(422, $this->callAs($user, 'POST', '/api/v1/projects/' . $project . '/discover/add', ['openalex_id' => 'nope'])->getStatusCode());

        // The cached search now marks it as already in the project (no new embedding call needed for that).
        $this->ai->append(new Response(503));
        $again = self::json($this->callAs($user, 'GET', '/api/v1/discover?q=' . rawurlencode('ai adoption') . '&project_id=' . $project))['data'];
        self::assertSame(1, $this->scholarly->searches, 'the second search came from the 7-day cache');
        self::assertTrue($again[1]['in_project']);
    }

    public function testDiscoverAnswers503WhenBothDatabasesFail(): void
    {
        $user = $this->createUser();
        $this->scholarly->down = true;
        $response = $this->callAs($user, 'GET', '/api/v1/discover?q=anything');
        self::assertSame(503, $response->getStatusCode());
        self::assertSame('DISCOVERY_UNAVAILABLE', self::json($response)['error']['code']);
        self::assertSame(422, $this->callAs($user, 'GET', '/api/v1/discover?q=a')->getStatusCode());
    }

    public function testCitationChasingListsReferencesAndCitingWorks(): void
    {
        $user = $this->createUser();
        $project = $this->createProject($user)['id'];
        $source = $this->readySource($project, $user, 'Paper', ['openalex_id' => 'W1']);
        $this->readySource($project, $user, 'Already here', ['openalex_id' => 'W2']);

        $references = self::json($this->callAs($user, 'GET', '/api/v1/projects/' . $project . '/sources/' . $source . '/references'))['data'];
        self::assertSame(['W2'], array_column($references, 'openalex_id'));
        self::assertTrue($references[0]['in_project']);
        $citing = self::json($this->callAs($user, 'GET', '/api/v1/projects/' . $project . '/sources/' . $source . '/cited-by'))['data'];
        self::assertSame(['W2', 'W1'], array_column($citing, 'openalex_id'));

        $noRecord = $this->readySource($project, $user, 'Notes', []);
        self::assertSame([], self::json($this->callAs($user, 'GET', '/api/v1/projects/' . $project . '/sources/' . $noRecord . '/references'))['data']);
    }

    public function testSuggestionsNeedAQuestionThenRunAndAreKept(): void
    {
        $user = $this->createUser();
        $plain = $this->createProject($user)['id'];
        self::assertSame(422, $this->callAs($user, 'POST', '/api/v1/projects/' . $plain . '/suggestions/queries')->getStatusCode());

        $project = $this->projectWithQuestion($user);
        self::assertSame(['queries' => [], 'generated_at' => null, 'job' => null], self::json($this->callAs($user, 'GET', '/api/v1/projects/' . $project . '/suggestions/queries'))['data']);

        $this->ai->append($this->aiResponse(202, ['job_id' => 'remote-suggest']));
        $started = $this->callAs($user, 'POST', '/api/v1/projects/' . $project . '/suggestions/queries');
        self::assertSame(202, $started->getStatusCode(), (string) $started->getBody());
        $sent = $this->sentPayload(0);
        self::assertSame('suggest_queries', $sent['type']);
        self::assertSame('Why do small firms adopt AI?', $sent['payload']['research_question']);
        self::assertSame(409, $this->callAs($user, 'POST', '/api/v1/projects/' . $project . '/suggestions/queries')->getStatusCode());

        $this->ai->append($this->aiResponse(200, [
            'status' => 'succeeded',
            'progress' => 100,
            // As the AI service reports it: Gemini failed, Groq answered.
            'usage' => [
                ['provider' => 'gemini', 'model' => 'gemini-flash-latest', 'tokens_in' => 0, 'tokens_out' => 0, 'latency_ms' => 400, 'outcome' => 'server_error'],
                ['provider' => 'groq', 'model' => 'gpt-oss-120b', 'tokens_in' => 50, 'tokens_out' => 40, 'latency_ms' => 900, 'outcome' => 'ok'],
            ],
            'result' => ['prompt_version' => 'q@1', 'queries' => [
                ['text' => 'AI adoption small firms Africa', 'rationale' => 'Region.'],
                ['text' => 'technology acceptance SMEs', 'rationale' => 'Theory.'],
            ]],
        ]));
        $job = self::json($started)['data']['job']['id'];
        self::assertSame('succeeded', self::json($this->callAs($user, 'GET', '/api/v1/jobs/' . $job))['data']['status']);
        self::assertSame(['failed', 'ok'], array_map('strval', $this->db()->fetchFirstColumn('SELECT outcome FROM ai_usage ORDER BY id')), 'detailed outcomes map onto the column');
        $kept = self::json($this->callAs($user, 'GET', '/api/v1/projects/' . $project . '/suggestions/queries'))['data'];
        self::assertSame(['AI adoption small firms Africa', 'technology acceptance SMEs'], $kept['queries']);
        self::assertNotNull($kept['generated_at']);
    }

    public function testTheCitationMapRunsWhenSourcesChangeAndShowsEdges(): void
    {
        $user = $this->createUser();
        $project = $this->createProject($user)['id'];
        $citing = $this->readySource($project, $user, 'Citing paper', ['doi' => '10.1/citing']);
        $cited = $this->readySource($project, $user, 'Cited paper', ['doi' => '10.1/cited']);
        $citingId = (int) $this->db()->fetchOne('SELECT id FROM sources WHERE uuid = ?', [$citing]);
        $citedId = (int) $this->db()->fetchOne('SELECT id FROM sources WHERE uuid = ?', [$cited]);
        $this->db()->insert('source_references', ['source_id' => $citingId, 'raw_text' => 'Cited paper (2020)', 'doi' => '10.1/cited']);
        $referenceId = (int) $this->db()->lastInsertId();

        $this->ai->append($this->aiResponse(202, ['job_id' => 'remote-citations']));
        $first = self::json($this->callAs($user, 'GET', '/api/v1/projects/' . $project . '/citations'))['data'];
        self::assertSame([], $first['edges']);
        self::assertCount(2, $first['nodes']);
        self::assertNotNull($first['job']);
        $sent = $this->sentPayload(0);
        self::assertSame('citation_analysis', $sent['type']);
        self::assertArrayNotHasKey('_fingerprint', $sent['payload'], 'PHP-only notes never reach the AI service');
        self::assertSame($referenceId, $sent['payload']['sources'][0]['references'][0]['reference_id']);

        $this->ai->append($this->aiResponse(200, [
            'status' => 'succeeded',
            'progress' => 100,
            'usage' => [],
            'result' => [
                'edges' => [['citing_source_id' => $citingId, 'cited_source_id' => $citedId, 'reference_id' => $referenceId, 'match_method' => 'doi', 'confidence' => 1.0]],
                'metrics' => [['source_id' => $citedId, 'in_degree' => 1, 'betweenness' => 0.5]],
                'cited_by' => [['source_id' => $citedId, 'cited_by_count' => 120, 'provider' => 'openalex']],
            ],
        ]));
        self::assertSame('succeeded', self::json($this->callAs($user, 'GET', '/api/v1/jobs/' . $first['job']['id']))['data']['status']);

        $graph = self::json($this->callAs($user, 'GET', '/api/v1/projects/' . $project . '/citations'))['data'];
        self::assertNull($graph['job'], 'nothing changed since the last run, so no new run');
        self::assertSame([['source' => $citing, 'target' => $cited]], $graph['edges']);
        $byId = array_column($graph['nodes'], null, 'id');
        self::assertSame(1, $byId[$cited]['in_degree']);
        self::assertSame(120, $byId[$cited]['cited_by_count']);
        self::assertSame(0.5, $byId[$cited]['betweenness']);
        self::assertNotNull($graph['generated_at']);
        self::assertSame($citedId, (int) $this->db()->fetchOne('SELECT matched_source_id FROM source_references WHERE id = ?', [$referenceId]));
    }

    public function testOtherUsersGet404(): void
    {
        $user = $this->createUser();
        $project = $this->createProject($user)['id'];
        $source = $this->readySource($project, $user, 'Paper', ['openalex_id' => 'W1']);
        $stranger = $this->createUser();
        foreach (['/suggestions/queries', '/citations', '/sources/' . $source . '/references', '/sources/' . $source . '/cited-by'] as $path) {
            self::assertSame(404, $this->callAs($stranger, 'GET', '/api/v1/projects/' . $project . $path)->getStatusCode(), $path);
        }
        self::assertSame(404, $this->callAs($stranger, 'POST', '/api/v1/projects/' . $project . '/discover/add', ['openalex_id' => 'W1'])->getStatusCode());
        self::assertSame(404, $this->callAs($stranger, 'GET', '/api/v1/discover?q=ai&project_id=' . $project)->getStatusCode());
    }

    private function projectWithQuestion(User $user): string
    {
        $project = $this->createProject($user)['id'];
        $updated = $this->callAs($user, 'PATCH', '/api/v1/projects/' . $project, ['research_question' => 'Why do small firms adopt AI?']);
        self::assertSame(200, $updated->getStatusCode(), (string) $updated->getBody());

        return $project;
    }

    /** @param array<string, mixed> $extra */
    private function readySource(string $projectUuid, User $user, string $title, array $extra): string
    {
        $uuid = Uuid::uuid4()->toString();
        $this->db()->insert('sources', $extra + [
            'uuid' => $uuid,
            'project_id' => (int) $this->db()->fetchOne('SELECT id FROM projects WHERE uuid = ?', [$projectUuid]),
            'added_by' => $user->id,
            'source_type' => 'pdf',
            'work_type' => 'journal_article',
            'title' => $title,
            'status' => 'ready',
            'authors' => '[]',
            'created_at' => '2026-12-01 10:00:00',
            'updated_at' => '2026-12-01 10:00:00',
        ]);

        return $uuid;
    }

    /** @return array<string, mixed> the decoded body PHP sent to the AI service */
    private function sentPayload(int $index): array
    {
        $jobs = array_values(array_filter($this->sent, static fn (RequestInterface $request): bool => $request->getMethod() === 'POST' && str_ends_with($request->getUri()->getPath(), '/jobs')));

        return json_decode((string) $jobs[$index]->getBody(), true);
    }

    /** @return list<float> */
    private static function vector(int $axis): array
    {
        $vector = array_fill(0, 384, 0.01);
        $vector[$axis] = 1.0;

        return $vector;
    }

    /** @param array<string, mixed> $body */
    private function aiResponse(int $status, array $body): Response
    {
        return new Response($status, ['Content-Type' => 'application/json'], json_encode($body, JSON_THROW_ON_ERROR));
    }
}

/** OpenAlex in memory: W1 cites W2; W2 is an open-access journal article. */
final class FakeScholarly implements PaperDatabase
{
    public bool $down = false;
    public int $searches = 0;

    public function searchOpenAlex(string $query, bool $openAccessOnly, int $page, int $perPage = 20): array
    {
        $this->guard();
        ++$this->searches;

        return ['total' => 2, 'works' => [self::w1(), self::w2()]];
    }

    public function work(string $idOrDoi): ?array
    {
        $this->guard();

        return match ($idOrDoi) {
            'W1' => self::w1(),
            'W2' => self::w2(),
            default => null,
        };
    }

    public function worksByIds(array $ids): array
    {
        return in_array('W2', $ids, true) ? [self::w2()] : [];
    }

    public function citing(string $id, int $limit = 25): array
    {
        return [self::w2(), self::w1()];
    }

    public function searchSemanticScholar(string $query, int $limit = 20): array
    {
        $this->guard();

        return [];
    }

    private function guard(): void
    {
        if ($this->down) {
            throw new \RuntimeException('down');
        }
    }

    /** @return array<string, mixed> */
    private static function w1(): array
    {
        return [
            'id' => 'https://openalex.org/W1',
            'doi' => 'https://doi.org/10.5555/w1',
            'display_name' => 'Digital tools in African firms',
            'publication_year' => 2021,
            'type' => 'article',
            'cited_by_count' => 10,
            'authorships' => [['author' => ['display_name' => 'Kofi Boateng']]],
            'abstract_inverted_index' => ['Firms' => [0], 'use' => [1], 'tools.' => [2]],
            'referenced_works' => ['https://openalex.org/W2'],
            'primary_location' => ['source' => ['display_name' => 'Journal of African Business']],
        ];
    }

    /** @return array<string, mixed> */
    private static function w2(): array
    {
        return [
            'id' => 'https://openalex.org/W2',
            'doi' => 'https://doi.org/10.5555/w2',
            'display_name' => 'Cost barriers to AI in SMEs: a survey',
            'publication_year' => 2024,
            'type' => 'article',
            'cited_by_count' => 40,
            'authorships' => [['author' => ['display_name' => 'Ama Mensah']]],
            'abstract_inverted_index' => ['Costs' => [0], 'slow' => [1], 'adoption.' => [2]],
            'referenced_works' => [],
            'best_oa_location' => ['pdf_url' => 'https://example.org/w2.pdf'],
            'primary_location' => ['source' => ['display_name' => 'Small Business Economics']],
        ];
    }
}
