<?php

declare(strict_types=1);

namespace App\Users\Http;

use App\Shared\Clock\Clock;
use App\Shared\Exception\UnauthorizedException;
use App\Shared\Http\RequestAttributes;
use App\Users\NotificationPrefs;
use App\Users\User;
use App\Users\UserPresenter;
use Doctrine\DBAL\Connection;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * GET /me/export (spec 5.4 Settings > Data): everything the user owns, as one
 * JSON file. Projects shared with them belong to someone else, so they are
 * left out. Built on request, never stored.
 */
final class DataExportController
{
    public function __construct(
        private readonly Connection $db,
        private readonly UserPresenter $presenter,
        private readonly Clock $clock,
    ) {
    }

    public function download(Request $request, Response $response): Response
    {
        $user = $request->getAttribute(RequestAttributes::USER);
        if (!$user instanceof User) {
            throw new UnauthorizedException();
        }
        $now = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'));
        $data = [
            'exported_at' => $now->format(DATE_ATOM),
            'profile' => $this->presenter->present($user) + ['notification_prefs' => NotificationPrefs::resolve($user)],
            'projects' => $this->projects($user->id),
        ];
        $response->getBody()->write((string) json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR));
        $file = 'skimr-data-' . $now->format('Y-m-d') . '.json';

        return $response
            ->withHeader('Content-Type', 'application/json; charset=utf-8')
            ->withHeader('Content-Disposition', 'attachment; filename="' . $file . '"')
            ->withHeader('Cache-Control', 'no-store');
    }

    /** @return list<array<string, mixed>> */
    private function projects(int $ownerId): array
    {
        $projects = [];
        foreach ($this->db->fetchAllAssociative(
            'SELECT id, uuid, title, research_question, language, status, created_at, updated_at
             FROM projects WHERE owner_id = ? AND deleted_at IS NULL ORDER BY id',
            [$ownerId],
        ) as $project) {
            $pid = (int) $project['id'];
            $sources = [];
            foreach ($this->db->fetchAllAssociative(
                'SELECT id, uuid, source_type, work_type, title, authors, year, venue, publisher, page_range, doi, url,
                        accessed_at, abstract, status, created_at
                 FROM sources WHERE project_id = ? ORDER BY id',
                [$pid],
            ) as $source) {
                $sid = (int) $source['id'];
                unset($source['id']);
                $source['authors'] = is_string($source['authors']) ? json_decode($source['authors'], true) : [];
                $source['findings'] = $this->db->fetchAllAssociative(
                    'SELECT text, quote, page, kind FROM findings WHERE source_id = ? ORDER BY id',
                    [$sid],
                );
                $sources[] = $source;
            }
            $syntheses = [];
            foreach ($this->db->fetchAllAssociative('SELECT id, version, language, created_at FROM syntheses WHERE project_id = ? ORDER BY version', [$pid]) as $synthesis) {
                $syntheses[] = [
                    'version' => (int) $synthesis['version'],
                    'language' => $synthesis['language'],
                    'created_at' => $synthesis['created_at'],
                    'items' => $this->db->fetchAllAssociative(
                        'SELECT kind, text FROM synthesis_items WHERE synthesis_id = ? ORDER BY ordinal, id',
                        [(int) $synthesis['id']],
                    ),
                ];
            }
            unset($project['id']);
            $projects[] = $project + [
                'disciplines' => $this->db->fetchFirstColumn(
                    'SELECT d.name FROM project_disciplines pd JOIN disciplines d ON d.id = pd.discipline_id WHERE pd.project_id = ? ORDER BY pd.ordinal',
                    [$pid],
                ),
                'sources' => $sources,
                'themes' => $this->db->fetchAllAssociative(
                    'SELECT name, description, run_no FROM themes WHERE project_id = ? ORDER BY run_no, id',
                    [$pid],
                ),
                'syntheses' => $syntheses,
            ];
        }

        return $projects;
    }
}
