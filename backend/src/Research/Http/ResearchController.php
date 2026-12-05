<?php

declare(strict_types=1);

namespace App\Research\Http;

use App\Projects\Project;
use App\Projects\ProjectRepository;
use App\Research\ResearchService;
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
use Ramsey\Uuid\Uuid;

/**
 * /api/v1/projects/{projectId}/{search,themes,methods,syntheses} (spec 10.2, F08-F11).
 * Reading needs `view`; running AI and editing need `edit`. No access is a 404.
 */
final class ResearchController
{
    public function __construct(
        private readonly ResearchService $research,
        private readonly ProjectRepository $projects,
        private readonly ProjectPolicy $policy,
        private readonly JsonResponder $json,
    ) {
    }

    /** @param array<string, string> $args */
    public function search(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        [, $project] = $this->project($request, $args, 'view');
        $query = $request->getQueryParams()['q'] ?? null;
        $query = is_string($query) ? trim($query) : '';
        if (mb_strlen($query) < 2 || mb_strlen($query) > 300) {
            throw new ValidationException(['q' => mb_strlen($query) > 300 ? 'validation.too_long' : 'validation.too_short']);
        }

        return $this->json->success($response, $this->research->search($project, $query));
    }

    /** @param array<string, string> $args */
    public function themes(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        [, $project] = $this->project($request, $args, 'view');

        return $this->json->success($response, $this->research->themes($project));
    }

    /** @param array<string, string> $args */
    public function runThemes(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        [$user, $project] = $this->project($request, $args, 'edit');

        return $this->json->success($response, ['job' => $this->research->runThemes($user, $project)->toArray()], [], 202);
    }

    /** @param array<string, string> $args */
    public function updateTheme(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        [, $project] = $this->project($request, $args, 'edit');
        $in = Input::fromRequest($request);
        $name = $in->has('name') ? $in->requiredString('name', 200) : null;
        $description = $in->has('description') ? $in->optionalString('description', 500) : null;
        $merge = $in->has('merge_with') ? $in->requiredString('merge_with', 36) : null;
        if ($merge !== null && $merge !== '' && !Uuid::isValid($merge)) {
            $in->addError('merge_with', 'validation.invalid');
        }
        if ($name === null && !$in->has('description') && $merge === null) {
            $in->addError('name', 'validation.required');
        }
        $in->validate();

        return $this->json->success($response, $this->research->updateTheme(
            $project,
            $args['themeId'] ?? '',
            $name,
            $description,
            $in->has('description'),
            $merge,
        ));
    }

    /** @param array<string, string> $args */
    public function methods(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        [$user, $project] = $this->project($request, $args, 'view');

        return $this->json->success($response, $this->research->methods($user, $project, $this->policy->can($user, 'edit', $project)));
    }

    /** @param array<string, string> $args */
    public function syntheses(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        [, $project] = $this->project($request, $args, 'view');

        return $this->json->success($response, $this->research->syntheses($project));
    }

    /** @param array<string, string> $args */
    public function generateSynthesis(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        [$user, $project] = $this->project($request, $args, 'edit');

        return $this->json->success($response, ['job' => $this->research->generateSynthesis($user, $project)->toArray()], [], 202);
    }

    /** @param array<string, string> $args */
    public function synthesis(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        [, $project] = $this->project($request, $args, 'view');

        return $this->json->success($response, $this->research->synthesis($project, $args['synthesisId'] ?? ''));
    }

    /** @param array<string, string> $args */
    public function updateSynthesis(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        [, $project] = $this->project($request, $args, 'edit');
        $body = $request->getParsedBody();
        $operations = is_array($body) ? ($body['operations'] ?? null) : null;
        if (!is_array($operations) || !array_is_list($operations) || $operations === [] || count($operations) > 50) {
            throw new ValidationException(['operations' => 'validation.invalid']);
        }
        $list = [];
        foreach ($operations as $operation) {
            if (!is_array($operation)) {
                throw new ValidationException(['operations' => 'validation.invalid']);
            }
            $list[] = $operation;
        }

        return $this->json->success($response, $this->research->updateSynthesis($project, $args['synthesisId'] ?? '', $list));
    }

    /**
     * @param array<string, string> $args
     * @return array{0: User, 1: Project}
     */
    private function project(ServerRequestInterface $request, array $args, string $ability): array
    {
        $user = $request->getAttribute(RequestAttributes::USER);
        if (!$user instanceof User) {
            throw new UnauthorizedException();
        }
        $project = $this->projects->findByUuid($args['projectId'] ?? '', $user->id);
        if ($project === null || !$this->policy->can($user, $ability, $project)) {
            throw new NotFoundException();
        }

        return [$user, $project];
    }
}
