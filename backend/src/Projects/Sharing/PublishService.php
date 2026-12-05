<?php

declare(strict_types=1);

namespace App\Projects\Sharing;

use App\Projects\Project;
use App\Research\ResearchRepository;
use App\Research\ResearchService;
use App\Security\Audit\AuditEvent;
use App\Security\Audit\AuditLogger;
use App\Shared\Clock\Clock;
use App\Shared\Exception\NotFoundException;
use App\Users\User;

/**
 * Publishing a synthesis as a public page (spec 5.1 and 6.7, F19). The owner
 * opts in per version; the link belongs to the project, so publishing a newer
 * version keeps the URL people already have.
 */
final class PublishService
{
    public function __construct(
        private readonly PublishedSynthesisRepository $published,
        private readonly ResearchRepository $research,
        private readonly ResearchService $syntheses,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {
    }

    /** @return array<string, mixed> the `Synthesis` shape, now with its public_url */
    public function publish(User $owner, Project $project, string $synthesisUuid): array
    {
        $synthesis = $this->research->synthesisByUuid($project->id, $synthesisUuid) ?? throw new NotFoundException();
        if (!$synthesis['is_public']) {
            $slug = $this->published->slugOfProject($project->id) ?? $this->newSlug($project->title);
            $this->published->publish($project->id, $synthesis['id'], $slug, $this->clock->now());
            $this->audit->log($owner, AuditEvent::SYNTHESIS_PUBLISHED, 'synthesis', $synthesis['uuid'], null, [
                'project' => $project->uuid,
                'version' => $synthesis['version'],
                'slug' => $slug,
            ]);
        }

        return $this->syntheses->synthesis($project, $synthesis['uuid']);
    }

    /** @return array<string, mixed> the `Synthesis` shape */
    public function unpublish(User $owner, Project $project, string $synthesisUuid): array
    {
        $synthesis = $this->research->synthesisByUuid($project->id, $synthesisUuid) ?? throw new NotFoundException();
        if ($synthesis['is_public']) {
            $this->published->unpublish($synthesis['id']);
            $this->audit->log($owner, AuditEvent::SYNTHESIS_UNPUBLISHED, 'synthesis', $synthesis['uuid'], null, [
                'project' => $project->uuid,
                'version' => $synthesis['version'],
                'slug' => $synthesis['public_slug'],
            ]);
        }

        return $this->syntheses->synthesis($project, $synthesis['uuid']);
    }

    /**
     * Readable and unguessable: the title's words and 8 random hex characters,
     * so a private project's other versions can't be found by guessing.
     */
    private function newSlug(string $title): string
    {
        $ascii = (string) (iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $title) ?: $title);
        $base = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($ascii)), '-');
        $base = $base === '' ? 'synthesis' : rtrim(substr($base, 0, 80), '-');
        do {
            $slug = $base . '-' . bin2hex(random_bytes(4));
        } while ($this->published->slugExists($slug));

        return $slug;
    }
}
