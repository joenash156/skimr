<?php

declare(strict_types=1);

namespace App\Tests\Projects;

use App\Tests\P2DatabaseTestCase;

/** Disciplines are their own table (normalised), linked to projects in order. */
final class ProjectDisciplinesTest extends P2DatabaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->db()->executeStatement('DELETE FROM project_disciplines');
        $this->db()->executeStatement('DELETE FROM disciplines');
    }

    public function testNamesAreStoredOnceAndKeptInOrder(): void
    {
        $user = $this->createUser();
        $first = $this->callAs($user, 'POST', '/api/v1/projects', [
            'title' => 'Teenage pregnancy',
            'disciplines' => ['Public health', '  public   HEALTH ', 'Sociology'],
        ]);
        self::assertSame(201, $first->getStatusCode(), (string) $first->getBody());
        self::assertSame(['Public health', 'Sociology'], self::json($first)['data']['disciplines']);

        $second = $this->callAs($user, 'POST', '/api/v1/projects', ['title' => 'Other', 'disciplines' => ['sociology']]);
        self::assertSame(['Sociology'], self::json($second)['data']['disciplines'], 'the existing name is reused');
        self::assertSame(2, (int) $this->db()->fetchOne('SELECT COUNT(*) FROM disciplines'));

        $id = self::json($first)['data']['id'];
        $updated = $this->callAs($user, 'PATCH', '/api/v1/projects/' . $id, ['disciplines' => ['Sociology', 'Demography']]);
        self::assertSame(['Sociology', 'Demography'], self::json($updated)['data']['disciplines']);
        self::assertSame(['Sociology', 'Demography'], self::json($this->callAs($user, 'GET', '/api/v1/projects/' . $id))['data']['disciplines']);
    }

    public function testRejectsMoreThanFiveOrInvalidNames(): void
    {
        $user = $this->createUser();

        foreach ([['a', 'b', 'c', 'd', 'e', 'f'], [''], [str_repeat('x', 81)], 'Public health'] as $disciplines) {
            $response = $this->callAs($user, 'POST', '/api/v1/projects', ['title' => 'T', 'disciplines' => $disciplines]);
            self::assertSame(422, $response->getStatusCode(), json_encode($disciplines, JSON_THROW_ON_ERROR));
            self::assertArrayHasKey('disciplines', self::json($response)['error']['fields']);
        }
    }

    public function testAProjectWithoutDisciplinesHasAnEmptyList(): void
    {
        $response = $this->callAs($this->createUser(), 'POST', '/api/v1/projects', ['title' => 'Bare']);

        self::assertSame([], self::json($response)['data']['disciplines']);
    }
}
