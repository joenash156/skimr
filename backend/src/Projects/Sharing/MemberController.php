<?php

declare(strict_types=1);

namespace App\Projects\Sharing;

use App\Projects\Project;
use App\Projects\ProjectRepository;
use App\Security\ProjectPolicy;
use App\Shared\Exception\NotFoundException;
use App\Shared\Exception\UnauthorizedException;
use App\Shared\Http\Input;
use App\Shared\Http\JsonResponder;
use App\Shared\Http\RequestAttributes;
use App\Users\User;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/** /projects/{id}/members and /invites/accept (contract tag "Sharing", F18). */
final class MemberController
{
    public function __construct(
        private readonly MemberService $members,
        private readonly ProjectRepository $projects,
        private readonly ProjectPolicy $policy,
        private readonly JsonResponder $json,
    ) {
    }

    /** @param array<string, string> $args */
    public function index(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $project = $this->ownedProject($request, $args);

        return $this->json->success($response, $this->members->list($project));
    }

    /** @param array<string, string> $args */
    public function invite(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $project = $this->ownedProject($request, $args);
        $in = Input::fromRequest($request);
        $email = $in->email('email');
        $role = $in->oneOf('role', Member::ROLES);
        $in->validate();

        return $this->json->created($response, $this->members->invite($project, $this->user($request), $email, $role));
    }

    /** @param array<string, string> $args */
    public function remove(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $project = $this->ownedProject($request, $args);
        $this->members->remove($project, $args['memberId'] ?? '');

        return $this->json->noContent($response);
    }

    public function accept(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user = $this->user($request);
        $in = Input::fromRequest($request);
        $token = $in->requiredString('token', 200);
        $in->validate();
        $project = $this->members->accept($user, $token);

        return $this->json->success($response, $project->toArray($this->projects->summaryFor($project, $user)));
    }

    /**
     * Only the owner manages sharing (spec 10.2); anyone else gets 404, as for
     * every project resource they can't act on.
     *
     * @param array<string, string> $args
     */
    private function ownedProject(ServerRequestInterface $request, array $args): Project
    {
        $user = $this->user($request);
        $project = $this->projects->findByUuid($args['projectId'] ?? '', $user->id) ?? throw new NotFoundException();
        if (!$this->policy->can($user, 'manage_members', $project)) {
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
