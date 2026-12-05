<?php

declare(strict_types=1);

namespace App\Tests\Demo;

use App\Demo\DemoProject;
use App\Media\CloudinaryService;
use App\Shared\Clock\FrozenClock;
use App\Tests\P2DatabaseTestCase;
use App\Users\User;
use Cloudinary\Cloudinary;
use Ramsey\Uuid\Uuid;

/** The demo project: export once, seed into any account with every result ready (R6). */
final class DemoProjectTest extends P2DatabaseTestCase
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
        // CI has no CLOUDINARY_URL; the sources endpoint needs a client, never called here.
        return [CloudinaryService::class => new CloudinaryService(new Cloudinary('cloudinary://test_key:test_secret@test_cloud'), new FrozenClock(self::NOW), 'skimr-test')];
    }

    public function testExportThenSeedCopiesEveryResultIntoAnotherAccount(): void
    {
        $author = $this->createUser();
        $projectUuid = $this->buildProject($author);
        $demo = $this->service(DemoProject::class);
        $fixture = json_decode(json_encode($demo->export($projectUuid), JSON_THROW_ON_ERROR), true);

        $viewer = $this->createUser();
        $seeded = $demo->import($viewer, $fixture);
        self::assertNotSame($projectUuid, $seeded);

        $project = self::json($this->callAs($viewer, 'GET', '/api/v1/projects/' . $seeded))['data'];
        self::assertSame('AI adoption in Ghanaian SMEs', $project['title']);
        self::assertSame(['Business'], $project['disciplines']);
        $sourcesResponse = $this->callAs($viewer, 'GET', '/api/v1/projects/' . $seeded . '/sources');
        self::assertSame(200, $sourcesResponse->getStatusCode(), (string) $sourcesResponse->getBody());
        $sources = self::json($sourcesResponse)['data'];
        self::assertSame(['Paper A', 'Paper B'], array_column($sources, 'title'));
        self::assertSame(['ready', 'ready'], array_column($sources, 'status'));

        $themesResponse = $this->callAs($viewer, 'GET', '/api/v1/projects/' . $seeded . '/themes');
        self::assertSame(200, $themesResponse->getStatusCode(), (string) $themesResponse->getBody());
        $themes = self::json($themesResponse)['data'];
        self::assertSame(['Cost barriers'], array_column($themes['themes'], 'name'));
        self::assertNotNull($themes['generated_at'], 'a finished job record dates the result');

        $versions = self::json($this->callAs($viewer, 'GET', '/api/v1/projects/' . $seeded . '/syntheses'))['data']['versions'];
        $synthesis = self::json($this->callAs($viewer, 'GET', '/api/v1/projects/' . $seeded . '/syntheses/' . $versions[0]['id']))['data'];
        $kinds = array_column($synthesis['items'], 'kind');
        self::assertSame(['heading', 'finding', 'interpretation'], $kinds);
        self::assertSame([1], $synthesis['items'][2]['supported_by'], 'the interpretation still points at its finding');
        self::assertSame($sources[0]['id'], $synthesis['items'][1]['finding']['source']['id']);

        $graph = self::json($this->callAs($viewer, 'GET', '/api/v1/projects/' . $seeded . '/citations'))['data'];
        self::assertSame([['source' => $sources[0]['id'], 'target' => $sources[1]['id']]], $graph['edges']);
        self::assertNull($graph['job'], 'the seeded map is current, so it does not rerun');
        self::assertSame(['AI adoption Ghana'], self::json($this->callAs($viewer, 'GET', '/api/v1/projects/' . $seeded . '/suggestions/queries'))['data']['queries']);

        // The author's project is untouched, and the viewer can't see it.
        self::assertSame(404, $this->callAs($viewer, 'GET', '/api/v1/projects/' . $projectUuid)->getStatusCode());
    }

    private function buildProject(User $user): string
    {
        $created = $this->callAs($user, 'POST', '/api/v1/projects', [
            'title' => 'AI adoption in Ghanaian SMEs',
            'research_question' => 'What holds AI adoption back?',
            'disciplines' => ['Business'],
        ]);
        $projectUuid = self::json($created)['data']['id'];
        $pid = (int) $this->db()->fetchOne('SELECT id FROM projects WHERE uuid = ?', [$projectUuid]);
        $ids = [];
        foreach (['Paper A', 'Paper B'] as $index => $title) {
            $this->db()->insert('sources', [
                'uuid' => Uuid::uuid4()->toString(), 'project_id' => $pid, 'added_by' => $user->id, 'source_type' => 'discovered',
                'work_type' => 'journal_article', 'title' => $title, 'status' => 'ready', 'authors' => '[{"given":"Ama","family":"Mensah"}]',
                'year' => 2024, 'created_at' => '2026-12-01 10:00:0' . $index, 'updated_at' => '2026-12-01 10:00:00',
            ]);
            $ids[] = (int) $this->db()->lastInsertId();
        }
        $this->db()->insert('source_chunks', [
            'source_id' => $ids[0], 'project_id' => $pid, 'section_kind' => 'results', 'page' => 2, 'ordinal' => 0,
            'text' => 'Costs were the main barrier for most firms.', 'embedding' => pack('g*', ...array_fill(0, 384, 0.1)),
        ]);
        $chunk = (int) $this->db()->lastInsertId();
        $this->db()->insert('findings', [
            'project_id' => $pid, 'source_id' => $ids[0], 'chunk_id' => $chunk, 'text' => 'Costs block adoption.',
            'quote' => 'Costs were the main barrier', 'page' => 2, 'kind' => 'synthesis',
        ]);
        $finding = (int) $this->db()->lastInsertId();
        $this->db()->insert('themes', ['uuid' => Uuid::uuid4()->toString(), 'project_id' => $pid, 'name' => 'Cost barriers', 'run_no' => 1, 'user_renamed' => 0]);
        $theme = (int) $this->db()->lastInsertId();
        foreach ($ids as $id) {
            $this->db()->insert('theme_sources', ['theme_id' => $theme, 'source_id' => $id, 'score' => 0.9]);
        }
        $this->db()->insert('syntheses', ['uuid' => Uuid::uuid4()->toString(), 'project_id' => $pid, 'version' => 1, 'language' => 'en', 'dropped_count' => 0, 'is_public' => 0, 'created_at' => '2026-12-01 11:00:00']);
        $synthesis = (int) $this->db()->lastInsertId();
        $this->db()->insert('synthesis_items', ['synthesis_id' => $synthesis, 'theme_id' => $theme, 'ordinal' => 0, 'kind' => 'heading', 'text' => 'Cost barriers']);
        $this->db()->insert('synthesis_items', ['synthesis_id' => $synthesis, 'theme_id' => $theme, 'ordinal' => 1, 'kind' => 'finding', 'text' => 'Costs block adoption.', 'finding_id' => $finding]);
        $this->db()->insert('synthesis_items', ['synthesis_id' => $synthesis, 'theme_id' => $theme, 'ordinal' => 2, 'kind' => 'interpretation', 'text' => 'Money matters most.']);
        $this->db()->insert('interpretation_support', ['synthesis_item_id' => (int) $this->db()->lastInsertId(), 'finding_id' => $finding]);
        $this->db()->insert('citation_edges', ['project_id' => $pid, 'citing_source_id' => $ids[0], 'cited_source_id' => $ids[1], 'match_method' => 'doi', 'confidence' => 1]);
        $discovery = $this->service(\App\Discovery\DiscoveryRepository::class);
        $discovery->saveSuggestions($pid, [['text' => 'AI adoption Ghana', 'rationale' => '']]);

        return $projectUuid;
    }
}
