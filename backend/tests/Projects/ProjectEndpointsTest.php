<?php

declare(strict_types=1);

namespace App\Tests\Projects;

use App\Tests\P2DatabaseTestCase;

final class ProjectEndpointsTest extends P2DatabaseTestCase
{
    public function testProjectCrudIncludesSummaryAndArchiveFilter(): void
    {
        $user = $this->createUser();
        $created = $this->createProject($user, 'Evidence in Ghana');
        self::assertSame('owner', $created['role']);
        self::assertSame(0, $created['source_count']);

        $updated = $this->callAs($user, 'PATCH', '/api/v1/projects/' . $created['id'], [
            'title' => 'Updated evidence review',
            'status' => 'archived',
        ]);
        self::assertSame(200, $updated->getStatusCode());
        self::assertSame('Updated evidence review', self::json($updated)['data']['title']);
        self::assertSame('archived', self::json($updated)['data']['status']);

        $active = $this->callAs($user, 'GET', '/api/v1/projects');
        self::assertSame([], self::json($active)['data']);
        $archived = $this->callAs($user, 'GET', '/api/v1/projects?status=archived');
        self::assertSame($created['id'], self::json($archived)['data'][0]['id']);

        $deleted = $this->callAs($user, 'DELETE', '/api/v1/projects/' . $created['id']);
        self::assertSame(204, $deleted->getStatusCode());
        self::assertSame(404, $this->callAs($user, 'GET', '/api/v1/projects/' . $created['id'])->getStatusCode());
    }

    public function testOtherUsersCannotReadOrListProjectsTheyDoNotBelongTo(): void
    {
        $owner = $this->createUser();
        $other = $this->createUser();
        $project = $this->createProject($owner);

        $response = $this->callAs($other, 'GET', '/api/v1/projects/' . $project['id']);
        self::assertSame(404, $response->getStatusCode());
        self::assertSame([], self::json($this->callAs($other, 'GET', '/api/v1/projects'))['data']);
    }
}
