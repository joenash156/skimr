<?php

declare(strict_types=1);

namespace App\Discovery\Http;

use App\Discovery\DiscoveryService;
use App\Discovery\Works;
use App\Projects\Project;
use App\Projects\ProjectRepository;
use App\Security\ProjectPolicy;
use App\Shared\Exception\NotFoundException;
use App\Shared\Exception\UnauthorizedException;
use App\Shared\Exception\ValidationException;
use App\Shared\Http\JsonResponder;
use App\Shared\Http\RequestAttributes;
use App\Shared\Settings\FeatureFlags;
use App\Sources\Http\SourceController;
use App\Sources\Source;
use App\Sources\SourceRepository;
use App\Users\User;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Ramsey\Uuid\Uuid;

/** Find sources, suggested searches, citation chasing and the citation map (docs/api/openapi.yaml, tag Discovery). */
final class DiscoveryController
{
    public function __construct(
        private readonly DiscoveryService $discovery,
        private readonly ProjectRepository $projects,
        private readonly SourceRepository $sources,
        private readonly ProjectPolicy $policy,
        private readonly SourceController $sourceController,
        private readonly JsonResponder $json,
        private readonly FeatureFlags $features,
    ) {
    }

    public function search(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $this->features->assertEnabled('discover');
        $user = $this->user($request);
        $params = $request->getQueryParams();
        $query = is_string($params['q'] ?? null) ? trim($params['q']) : '';
        $page = $params['page'] ?? '1';
        $openAccess = $params['open_access'] ?? 'false';
        $projectId = $params['project_id'] ?? null;
        $errors = [];
        if (mb_strlen($query) < 2 || mb_strlen($query) > 300) {
            $errors['q'] = mb_strlen($query) > 300 ? 'validation.too_long' : 'validation.too_short';
        }
        if (!is_string($page) || !ctype_digit($page) || (int) $page < 1 || (int) $page > 5) {
            $errors['page'] = 'validation.invalid';
        }
        if (!in_array($openAccess, ['true', 'false', '1', '0'], true)) {
            $errors['open_access'] = 'validation.invalid';
        }
        if ($projectId !== null && (!is_string($projectId) || !Uuid::isValid($projectId))) {
            $errors['project_id'] = 'validation.invalid';
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }
        $project = is_string($projectId) ? $this->project($user, $projectId, 'view') : null;

        $found = $this->discovery->search($query, $project, in_array($openAccess, ['true', '1'], true), (int) $page);

        return $this->json->paginated($response, $found['items'], (int) $page, 20, $found['total']);
    }

    /** @param array<string, string> $args */
    public function add(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $this->features->assertEnabled('discover');
        $user = $this->user($request);
        $project = $this->project($user, $args['projectId'] ?? '', 'edit');
        $body = $request->getParsedBody();
        $id = Works::openAlexId(is_array($body) ? ($body['openalex_id'] ?? null) : null);
        if ($id === null || !is_string($body['openalex_id'] ?? null) || preg_match('/^W[0-9]{1,12}$/', $body['openalex_id']) !== 1) {
            throw new ValidationException(['openalex_id' => 'validation.invalid']);
        }
        $added = $this->discovery->add($user, $project, $id);

        return $this->json->created($response, [
            'source' => $this->sourceController->presentSource($added['source'], $user, $added['job']),
            'job' => $added['job']->toArray(),
        ]);
    }

    /** @param array<string, string> $args */
    public function suggestions(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $this->features->assertEnabled('discover');
        $user = $this->user($request);

        return $this->json->success($response, $this->discovery->suggestions($this->project($user, $args['projectId'] ?? '', 'view')));
    }

    /** @param array<string, string> $args */
    public function suggest(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $this->features->assertEnabled('discover');
        $user = $this->user($request);
        $job = $this->discovery->suggest($user, $this->project($user, $args['projectId'] ?? '', 'edit'));

        return $this->json->success($response, ['job' => $job->toArray()], [], 202);
    }

    /** @param array<string, string> $args */
    public function references(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        [$project, $source] = $this->source($request, $args);

        return $this->json->success($response, $this->discovery->references($project, $source));
    }

    /** @param array<string, string> $args */
    public function citedBy(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        [$project, $source] = $this->source($request, $args);

        return $this->json->success($response, $this->discovery->citedBy($project, $source));
    }

    /** @param array<string, string> $args */
    public function citations(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->user($request);
        $project = $this->project($user, $args['projectId'] ?? '', 'view');

        return $this->json->success(
            $response,
            $this->discovery->citations($user, $project, $this->policy->can($user, 'edit', $project)),
        );
    }

    /**
     * @param array<string, string> $args
     * @return array{0: Project, 1: Source}
     */
    private function source(ServerRequestInterface $request, array $args): array
    {
        $user = $this->user($request);
        $project = $this->project($user, $args['projectId'] ?? '', 'view');
        $source = $this->sources->findByUuid($user, $project, $args['sourceId'] ?? '') ?? throw new NotFoundException();

        return [$project, $source];
    }

    private function project(User $user, string $uuid, string $ability): Project
    {
        $project = $this->projects->findByUuid($uuid, $user->id);
        if ($project === null || !$this->policy->can($user, $ability, $project)) {
            throw new NotFoundException();
        }

        return $project;
    }

    private function user(ServerRequestInterface $request): User
    {
        $user = $request->getAttribute(RequestAttributes::USER);

        return $user instanceof User ? $user : throw new UnauthorizedException();
    }
}
