<?php

declare(strict_types=1);

namespace App\Projects\Sharing;

use App\Projects\ProjectRepository;
use App\Security\ProjectPolicy;
use App\Shared\Exception\NotFoundException;
use App\Shared\Exception\UnauthorizedException;
use App\Shared\Http\JsonResponder;
use App\Shared\Http\RequestAttributes;
use App\Users\User;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * POST/DELETE /projects/{id}/syntheses/{sid}/publish (contract tag "Sharing", F19).
 * Only the owner publishes; anyone else gets 404, as for sharing.
 */
final class PublishController
{
    public function __construct(
        private readonly PublishService $publishing,
        private readonly ProjectRepository $projects,
        private readonly ProjectPolicy $policy,
        private readonly JsonResponder $json,
    ) {
    }

    /** @param array<string, string> $args */
    public function publish(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        [$user, $project] = $this->owned($request, $args);

        return $this->json->success($response, $this->publishing->publish($user, $project, $args['synthesisId'] ?? ''));
    }

    /** @param array<string, string> $args */
    public function unpublish(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        [$user, $project] = $this->owned($request, $args);

        return $this->json->success($response, $this->publishing->unpublish($user, $project, $args['synthesisId'] ?? ''));
    }

    /**
     * @param array<string, string> $args
     * @return array{0: User, 1: \App\Projects\Project}
     */
    private function owned(ServerRequestInterface $request, array $args): array
    {
        $user = $request->getAttribute(RequestAttributes::USER);
        if (!$user instanceof User) {
            throw new UnauthorizedException();
        }
        $project = $this->projects->findByUuid($args['projectId'] ?? '', $user->id) ?? throw new NotFoundException();
        if (!$this->policy->can($user, 'manage_members', $project)) {
            throw new NotFoundException();
        }

        return [$user, $project];
    }
}
