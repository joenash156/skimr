<?php

declare(strict_types=1);

namespace App\Tests\Projects;

use App\Tests\P2DatabaseTestCase;

/** GET /me/overview (Overview stat cards and charts). */
final class OverviewTest extends P2DatabaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->db()->executeStatement('DELETE FROM syntheses');
    }

    public function testCountsOnlyTheUsersOwnProjectsAndFillsEveryDay(): void
    {
        $ama = $this->createUser();
        $kofi = $this->createUser();
        $mine = $this->createProject($ama, 'Mine');
        $theirs = $this->createProject($kofi, 'Theirs');
        $this->source($mine['id'], 'journal_article', 'ready', '2026-12-03 10:00:00');
        $this->source($mine['id'], 'report', 'processing', '2026-12-03 11:00:00');
        $this->source($mine['id'], 'journal_article', 'ready', '2026-11-20 09:00:00', 'text');
        $this->source($theirs['id'], 'journal_article', 'ready', '2026-12-03 10:00:00');

        $response = $this->callAs($ama, 'GET', '/api/v1/me/overview');

        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $data = self::json($response)['data'];
        self::assertSame(1, $data['projects']);
        self::assertSame(3, $data['sources']);
        self::assertSame(2, $data['ready_sources']);
        self::assertSame(0, $data['findings']);
        self::assertSame(
            [['kind' => 'journal_article', 'count' => 1], ['kind' => 'report', 'count' => 1], ['kind' => 'text', 'count' => 1]],
            $data['sources_by_type'],
        );
        self::assertCount(30, $data['sources_per_day']);
        self::assertSame('2026-12-04', $data['sources_per_day'][29]['day']);
        $byDay = array_column($data['sources_per_day'], 'count', 'day');
        self::assertSame(2, $byDay['2026-12-03']);
        self::assertSame(1, $byDay['2026-11-20']);
    }

    public function testANewUserGetsZeros(): void
    {
        $response = $this->callAs($this->createUser(), 'GET', '/api/v1/me/overview');

        $data = self::json($response)['data'];
        self::assertSame(0, $data['sources']);
        self::assertSame([], $data['sources_by_type']);
        self::assertCount(30, $data['sources_per_day']);
    }

    public function testNeedsSignIn(): void
    {
        self::assertSame(401, $this->request('GET', '/api/v1/me/overview')->getStatusCode());
    }

    private function source(string $projectUuid, string $workType, string $status, string $createdAt, string $sourceType = 'pdf'): void
    {
        $projectId = (int) $this->db()->fetchOne('SELECT id FROM projects WHERE uuid = ?', [$projectUuid]);
        $owner = (int) $this->db()->fetchOne('SELECT owner_id FROM projects WHERE id = ?', [$projectId]);
        $this->db()->insert('sources', [
            'uuid' => \Ramsey\Uuid\Uuid::uuid4()->toString(),
            'project_id' => $projectId,
            'added_by' => $owner,
            'source_type' => $sourceType,
            'work_type' => $workType,
            'status' => $status,
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ]);
    }
}
