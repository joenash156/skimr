<?php

declare(strict_types=1);

namespace App\Projects;

use App\Security\ProjectPolicy;
use App\Shared\Exception\NotFoundException;
use App\Shared\Exception\UnauthorizedException;
use App\Shared\Exception\ValidationException;
use App\Shared\Http\Input;
use App\Shared\Http\JsonResponder;
use App\Shared\Http\RequestAttributes;
use App\Users\User;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final class ProjectController
{
    public function __construct(
        private readonly ProjectRepository $projects,
        private readonly ProjectPolicy $policy,
        private readonly JsonResponder $json,
    ) {
    }

    public function index(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user = $this->currentUser($request);
        $page = max(1, (int) ($request->getQueryParams()['page'] ?? 1));
        $perPage = min(100, max(1, (int) ($request->getQueryParams()['per_page'] ?? 20)));
        $params = $request->getQueryParams();
        $status = $params['status'] ?? Project::STATUS_ACTIVE;
        $sort = $params['sort'] ?? 'updated';
        $scope = $params['scope'] ?? 'all';
        $query = $params['q'] ?? null;
        $errors = [];
        if (!is_string($status) || !in_array($status, [Project::STATUS_ACTIVE, Project::STATUS_ARCHIVED], true)) {
            $errors['status'] = 'validation.invalid';
        }
        if (!is_string($sort) || !in_array($sort, ['updated', 'created', 'title'], true)) {
            $errors['sort'] = 'validation.invalid';
        }
        if (!is_string($scope) || !in_array($scope, ['all', 'mine', 'shared'], true)) {
            $errors['scope'] = 'validation.invalid';
        }
        if ($query !== null && mb_strlen($query) > 100) {
            $errors['q'] = 'validation.too_long';
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }

        $result = $this->projects->findForUser(
            $user,
            $page,
            $perPage,
            (string) $status,
            $query,
            (string) $sort,
            (string) $scope,
        );

        return $this->json->paginated(
            $response,
            array_map(static fn (Project $project): array => $project->toArray(), $result['items']),
            $page,
            $perPage,
            $result['total'],
        );
    }

    /** @param array<string, string> $args */
    public function show(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $project = $this->project($args['projectId'] ?? '', $this->currentUser($request)->id);
        $this->assertCan($request, 'view', $project);
        $user = $this->currentUser($request);

        return $this->json->success($response, $project->toArray($this->projects->summaryFor($project, $user)));
    }

    public function create(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user = $this->currentUser($request);
        $in = Input::fromRequest($request);
        $language = $in->optionalLocale('language');
        if ($in->has('language') && $language === null) {
            $in->addError('language', 'validation.invalid');
        }
        $values = [
            'title' => $in->requiredString('title', 200),
            'research_question' => $in->optionalString('research_question', 2000),
            'language' => $language ?? 'en',
            'disciplines' => $this->disciplines($in),
        ];
        $in->validate();

        $project = $this->projects->create($user->id, $values);

        return $this->json->created($response, $project->toArray());
    }

    /** @param array<string, string> $args */
    public function update(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $project = $this->project($args['projectId'] ?? '', $this->currentUser($request)->id);
        $this->assertCan($request, 'edit', $project);
        $in = Input::fromRequest($request);
        $values = [];
        if ($in->has('title')) {
            $values['title'] = $in->requiredString('title', 200);
        }
        if ($in->has('research_question')) {
            $values['research_question'] = $in->optionalString('research_question', 2000);
        }
        if ($in->has('disciplines')) {
            $values['disciplines'] = $this->disciplines($in);
        }
        if ($in->has('language')) {
            $language = $in->optionalLocale('language');
            if ($language === null) {
                $in->addError('language', 'validation.invalid');
            } else {
                $values['language'] = $language;
            }
        }
        if ($in->has('status')) {
            $values['status'] = $in->oneOf('status', [Project::STATUS_ACTIVE, Project::STATUS_ARCHIVED]);
        }
        $in->validate();
        if (array_key_exists('status', $values) && $project->ownerId !== $this->currentUser($request)->id) {
            throw new NotFoundException();
        }

        $project = $this->projects->update($project, $values);

        $user = $this->currentUser($request);

        return $this->json->success($response, $project->toArray($this->projects->summaryFor($project, $user)));
    }

    /** @param array<string, string> $args */
    public function delete(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $project = $this->project($args['projectId'] ?? '', $this->currentUser($request)->id);
        $this->assertCan($request, 'delete', $project);
        $this->projects->softDelete($project);

        return $this->json->noContent($response);
    }

    private function project(string $uuid, int $viewerUserId): Project
    {
        return $this->projects->findByUuid($uuid, $viewerUserId) ?? throw new NotFoundException();
    }

    private function assertCan(ServerRequestInterface $request, string $ability, Project $project): void
    {
        if (!$this->policy->can($this->currentUser($request), $ability, $project)) {
            throw new NotFoundException();
        }
    }

    /**
     * `disciplines`: up to 5 names of at most 80 characters (spec 9.2, normalised).
     *
     * @return list<string>
     */
    private function disciplines(Input $in): array
    {
        if (!$in->has('disciplines') || $in->raw('disciplines') === null) {
            return [];
        }
        $names = Disciplines::fromInput($in->raw('disciplines'));
        if ($names === null) {
            $in->addError('disciplines', 'validation.invalid');

            return [];
        }

        return $names;
    }

    private function currentUser(ServerRequestInterface $request): User
    {
        $user = $request->getAttribute(RequestAttributes::USER);

        return $user instanceof User ? $user : throw new UnauthorizedException();
    }
}
