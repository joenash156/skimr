<?php

declare(strict_types=1);

namespace App\Tests\Research;

use App\Ai\AiServiceClient;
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

/** Search, themes, methods and syntheses (R2, F08-F11). */
final class ResearchEndpointsTest extends P2DatabaseTestCase
{
    private MockHandler $ai;
    /** @var list<RequestInterface> */
    private array $sent = [];

    protected function setUp(): void
    {
        $this->ai = new MockHandler();
        parent::setUp();
        foreach (['interpretation_support', 'synthesis_items', 'syntheses', 'theme_sources', 'themes'] as $table) {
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
            // CI has no CLOUDINARY_URL: JobService needs a CloudinaryService, never called here.
            CloudinaryService::class => new CloudinaryService(new Cloudinary('cloudinary://test_key:test_secret@test_cloud'), $clock, 'skimr-test'),
        ];
    }

    public function testSearchRanksByMeaningAndKeywordsAndHighlightsTerms(): void
    {
        [$user, $project, $sources] = $this->projectWithSources();
        // The query vector points at the second source's passage.
        $this->ai->append($this->aiResponse(200, ['vectors' => [self::vector(2)]]));

        $response = $this->callAs($user, 'GET', '/api/v1/projects/' . $project . '/search?q=' . rawurlencode('cost barrier'));

        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $results = self::json($response)['data'];
        self::assertNotEmpty($results);
        self::assertSame($sources[1], $results[0]['source']['id']);
        self::assertSame(1.0, $results[0]['score']);
        $text = $results[0]['text'];
        foreach ($results[0]['highlights'] as [$start, $end]) {
            self::assertContains(mb_strtolower(mb_substr($text, $start, $end - $start)), ['cost', 'barrier']);
        }
    }

    public function testSearchFallsBackToKeywordsWhenTheAiServiceIsAsleep(): void
    {
        [$user, $project] = $this->projectWithSources();
        $this->ai->append(new Response(503));

        $response = $this->callAs($user, 'GET', '/api/v1/projects/' . $project . '/search?q=electricity');

        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        self::assertStringContainsString('electricity', mb_strtolower(self::json($response)['data'][0]['text']));
    }

    public function testOtherUsersGet404OnEveryResearchEndpoint(): void
    {
        [, $project] = $this->projectWithSources();
        $stranger = $this->createUser();

        foreach (['/search?q=cost', '/themes', '/methods', '/syntheses'] as $path) {
            self::assertSame(404, $this->callAs($stranger, 'GET', '/api/v1/projects/' . $project . $path)->getStatusCode(), $path);
        }
        self::assertSame(404, $this->callAs($stranger, 'POST', '/api/v1/projects/' . $project . '/themes')->getStatusCode());
    }

    public function testThemesRunPollRenameAndMerge(): void
    {
        [$user, $project, $sources] = $this->projectWithSources();
        $this->ai->append($this->aiResponse(202, ['job_id' => 'remote-themes']));

        $started = $this->callAs($user, 'POST', '/api/v1/projects/' . $project . '/themes');
        self::assertSame(202, $started->getStatusCode(), (string) $started->getBody());
        $job = self::json($started)['data']['job'];
        $payload = json_decode((string) $this->sent[0]->getBody(), true);
        self::assertSame('cluster_project', $payload['type']);
        self::assertCount(3, $payload['payload']['sources']);
        self::assertCount(384, $payload['payload']['sources'][0]['vector']);
        self::assertSame(409, $this->callAs($user, 'POST', '/api/v1/projects/' . $project . '/themes')->getStatusCode());

        $ids = array_map(static fn (array $source): int => $source['source_id'], $payload['payload']['sources']);
        $this->ai->append($this->aiResponse(200, [
            'status' => 'succeeded',
            'progress' => 100,
            'usage' => [],
            'result' => [
                'prompt_version' => 'themes@1',
                'themes' => [
                    ['name' => 'Cost barriers', 'description' => 'Money.', 'source_ids' => [$ids[0], $ids[1]], 'scores' => [0.9, 0.8]],
                    ['name' => 'Skills gap', 'description' => 'Training.', 'source_ids' => [$ids[2], 999999], 'scores' => [0.7, 0.6]],
                ],
                'unclustered' => [],
            ],
        ]));
        self::assertSame('succeeded', self::json($this->callAs($user, 'GET', '/api/v1/jobs/' . $job['id']))['data']['status']);

        $run = self::json($this->callAs($user, 'GET', '/api/v1/projects/' . $project . '/themes'))['data'];
        self::assertSame(1, $run['run_no']);
        self::assertSame(['Cost barriers', 'Skills gap'], array_column($run['themes'], 'name'));
        self::assertCount(1, $run['themes'][1]['sources'], 'an id PHP never sent is ignored');
        self::assertSame($sources[0], $run['themes'][0]['sources'][0]['source']['id']);
        self::assertNotEmpty($run['themes'][0]['quotes']);

        $renamed = $this->callAs($user, 'PATCH', '/api/v1/projects/' . $project . '/themes/' . $run['themes'][0]['id'], ['name' => 'Costs']);
        self::assertSame('Costs', self::json($renamed)['data']['themes'][0]['name']);
        self::assertTrue(self::json($renamed)['data']['themes'][0]['user_renamed']);

        $merged = $this->callAs($user, 'PATCH', '/api/v1/projects/' . $project . '/themes/' . $run['themes'][0]['id'], ['merge_with' => $run['themes'][1]['id']]);
        $themes = self::json($merged)['data']['themes'];
        self::assertCount(1, $themes);
        self::assertCount(3, $themes[0]['sources']);
    }

    public function testThemesNeedTwoReadySources(): void
    {
        $user = $this->createUser();
        $project = $this->createProject($user)['id'];

        $response = $this->callAs($user, 'POST', '/api/v1/projects/' . $project . '/themes');

        self::assertSame(422, $response->getStatusCode());
        self::assertSame('NOT_ENOUGH_SOURCES', self::json($response)['error']['code']);
    }

    public function testSynthesisKeepsOnlyVerifiedFindingsAndSupportedInterpretations(): void
    {
        [$user, $project] = $this->projectWithSources();
        self::assertSame('THEMES_REQUIRED', self::json($this->callAs($user, 'POST', '/api/v1/projects/' . $project . '/syntheses'))['error']['code']);
        $this->seedThemes($project);

        $this->ai->append($this->aiResponse(202, ['job_id' => 'remote-synth']));
        $started = $this->callAs($user, 'POST', '/api/v1/projects/' . $project . '/syntheses');
        self::assertSame(202, $started->getStatusCode(), (string) $started->getBody());
        $payload = json_decode((string) $this->sent[0]->getBody(), true)['payload'];
        $theme = $payload['themes'][0];
        $chunk = $theme['chunks'][0];
        $chunkText = (string) $this->db()->fetchOne('SELECT text FROM source_chunks WHERE id = ?', [$chunk['chunk_id']]);

        $this->ai->append($this->aiResponse(200, [
            'status' => 'succeeded',
            'progress' => 100,
            'usage' => [],
            'result' => [
                'prompt_version' => 'synthesize@3',
                'dropped_count' => 1,
                'themes' => [[
                    'theme_id' => $theme['theme_id'],
                    'findings' => [
                        ['key' => 'f1', 'text' => 'A real finding.', 'chunk_id' => $chunk['chunk_id'], 'quote' => mb_substr($chunkText, 0, 40)],
                        ['key' => 'f2', 'text' => 'An invented one.', 'chunk_id' => $chunk['chunk_id'], 'quote' => 'words that are not in the passage'],
                        ['key' => 'f3', 'text' => 'Another project.', 'chunk_id' => 999999, 'quote' => 'x'],
                    ],
                    'interpretations' => [
                        ['text' => 'Supported.', 'supported_by' => ['f1']],
                        ['text' => 'Rests on an invented finding.', 'supported_by' => ['f1', 'f2']],
                    ],
                    'dropped_count' => 1,
                ]],
            ],
        ]));
        $this->callAs($user, 'GET', '/api/v1/jobs/' . self::json($started)['data']['job']['id']);

        $list = self::json($this->callAs($user, 'GET', '/api/v1/projects/' . $project . '/syntheses'))['data'];
        self::assertCount(1, $list['versions']);
        self::assertSame(4, $list['versions'][0]['dropped_count'], '1 from Python + 2 findings + 1 interpretation');

        $synthesis = self::json($this->callAs($user, 'GET', '/api/v1/projects/' . $project . '/syntheses/' . $list['versions'][0]['id']))['data'];
        self::assertSame(['heading', 'finding', 'interpretation'], array_column($synthesis['items'], 'kind'));
        self::assertSame([1], $synthesis['items'][2]['supported_by']);
        self::assertSame('A real finding.', $synthesis['items'][1]['finding']['text']);

        $edited = $this->callAs($user, 'PATCH', '/api/v1/projects/' . $project . '/syntheses/' . $synthesis['id'], ['operations' => [
            ['op' => 'edit', 'key' => 0, 'text' => 'Costs'],
            ['op' => 'add_note', 'after_key' => 2, 'text' => 'Check the 2023 report.'],
        ]]);
        self::assertSame(200, $edited->getStatusCode(), (string) $edited->getBody());
        $items = self::json($edited)['data']['items'];
        self::assertSame('Costs', $items[0]['text']);
        self::assertSame(['heading', 'finding', 'interpretation', 'user_text'], array_column($items, 'kind'));

        $refused = $this->callAs($user, 'PATCH', '/api/v1/projects/' . $project . '/syntheses/' . $synthesis['id'], ['operations' => [
            ['op' => 'edit', 'key' => 1, 'text' => 'Rewriting a finding'],
        ]]);
        self::assertSame(422, $refused->getStatusCode());
    }

    public function testMethodsTableQuotesEachCell(): void
    {
        [$user, $project, $sources] = $this->projectWithSources();
        $sourceId = (int) $this->db()->fetchOne('SELECT id FROM sources WHERE uuid = ?', [$sources[0]]);
        $chunkId = (int) $this->db()->fetchOne('SELECT id FROM source_chunks WHERE source_id = ?', [$sourceId]);
        $this->db()->insert('source_methods', ['source_id' => $sourceId, 'design' => 'survey', 'sample_size' => 312, 'countries' => '["GH"]', 'period_start' => 2021, 'period_end' => 2022]);
        $this->db()->insert('findings', ['project_id' => $this->projectId($project), 'source_id' => $sourceId, 'chunk_id' => $chunkId, 'text' => 'survey', 'quote' => 'a survey of firms', 'page' => 4, 'kind' => 'method_design']);

        $rows = self::json($this->callAs($user, 'GET', '/api/v1/projects/' . $project . '/methods'))['data']['rows'];

        self::assertCount(3, $rows);
        self::assertSame(['value' => 'survey', 'quote' => 'a survey of firms', 'page' => 4], $rows[0]['design']);
        self::assertSame(['value' => '2021–2022', 'quote' => null, 'page' => null], $rows[0]['period']);
        self::assertSame('GH', $rows[0]['countries']['value']);
    }

    /** @return array{0: User, 1: string, 2: list<string>} user, project uuid, source uuids */
    private function projectWithSources(): array
    {
        $user = $this->createUser();
        $project = $this->createProject($user)['id'];
        $texts = [
            'Small firms report that electricity outages make cloud tools expensive to run.',
            'The main cost barrier for 62% of firms was the price of software licences.',
            'Managers with digital training adopted new tools twice as often.',
        ];
        $uuids = [];
        foreach ($texts as $index => $text) {
            $uuids[] = $this->readySource($project, $user, $text, $index + 1);
        }

        return [$user, $project, $uuids];
    }

    private function readySource(string $projectUuid, User $user, string $text, int $direction): string
    {
        $projectId = $this->projectId($projectUuid);
        $uuid = Uuid::uuid4()->toString();
        $this->db()->insert('sources', [
            'uuid' => $uuid, 'project_id' => $projectId, 'added_by' => $user->id, 'source_type' => 'pdf',
            'work_type' => 'journal_article', 'title' => 'Paper ' . $direction, 'status' => 'ready',
            'authors' => '[{"given":"Ama","family":"Mensah"}]', 'year' => 2024,
            'created_at' => '2026-12-0' . $direction . ' 10:00:00', 'updated_at' => '2026-12-01 10:00:00',
        ]);
        $sourceId = (int) $this->db()->lastInsertId();
        $this->db()->insert('source_chunks', [
            'source_id' => $sourceId, 'project_id' => $projectId, 'section_kind' => 'results', 'page' => 3,
            'ordinal' => 0, 'text' => $text, 'embedding' => pack('g*', ...self::vector($direction)),
        ]);
        $this->db()->insert('findings', [
            'project_id' => $projectId, 'source_id' => $sourceId, 'chunk_id' => (int) $this->db()->lastInsertId(),
            'text' => 'Finding ' . $direction, 'quote' => mb_substr($text, 0, 30), 'page' => 3, 'kind' => 'key_finding',
        ]);

        return $uuid;
    }

    private function seedThemes(string $projectUuid): void
    {
        $projectId = $this->projectId($projectUuid);
        $this->db()->insert('themes', ['uuid' => Uuid::uuid4()->toString(), 'project_id' => $projectId, 'name' => 'Cost barriers', 'run_no' => 1, 'user_renamed' => 0]);
        $themeId = (int) $this->db()->lastInsertId();
        foreach ($this->db()->fetchFirstColumn('SELECT id FROM sources WHERE project_id = ?', [$projectId]) as $sourceId) {
            $this->db()->insert('theme_sources', ['theme_id' => $themeId, 'source_id' => (int) $sourceId, 'score' => 0.8]);
        }
    }

    private function projectId(string $uuid): int
    {
        return (int) $this->db()->fetchOne('SELECT id FROM projects WHERE uuid = ?', [$uuid]);
    }

    /** @return list<float> a unit-ish vector pointing mostly along one axis */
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
