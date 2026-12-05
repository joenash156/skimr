<?php

declare(strict_types=1);

namespace App\Tests;

use App\Auth\Jwt\JwtService;
use App\Shared\Clock\Clock;
use App\Shared\Clock\FrozenClock;
use App\Users\User;
use Psr\Http\Message\ResponseInterface;

abstract class P2DatabaseTestCase extends DatabaseTestCase
{
    protected const NOW = '2026-12-04 01:00:00';

    protected function setUp(): void
    {
        parent::setUp();
        $db = $this->db();
        $db->executeStatement('SET FOREIGN_KEY_CHECKS = 0');
        foreach ([
            'notifications',
            'usage_counters',
            'ai_usage',
            'findings',
            'ai_jobs',
            'source_methods',
            'source_references',
            'source_chunks',
            'source_sections',
            'source_files',
            'sources',
            'project_members',
            'projects',
        ] as $table) {
            $db->executeStatement('TRUNCATE TABLE ' . $table);
        }
        $db->executeStatement('SET FOREIGN_KEY_CHECKS = 1');
    }

    /** @return array<string, mixed> */
    protected function containerOverrides(): array
    {
        return [Clock::class => new FrozenClock(self::NOW)] + $this->p2Overrides();
    }

    /** @return array<string, mixed> */
    protected function p2Overrides(): array
    {
        return [];
    }

    protected function bearer(User $user): string
    {
        return 'Bearer ' . $this->service(JwtService::class)->issueAccessToken($user)->token;
    }

    /** @param array<string, mixed>|null $body */
    protected function callAs(User $user, string $method, string $path, ?array $body = null): ResponseInterface
    {
        return $this->request($method, $path, ['Authorization' => $this->bearer($user)], $body);
    }

    /** @return array<string, mixed> */
    protected function createProject(User $user, string $title = 'Research project'): array
    {
        $response = $this->callAs($user, 'POST', '/api/v1/projects', ['title' => $title]);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());

        return self::json($response)['data'];
    }
}
