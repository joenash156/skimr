<?php

declare(strict_types=1);

namespace App\Ai\Http;

use App\Ai\AiJobRepository;
use App\Ai\JobService;
use App\Projects\ProjectRepository;
use App\Security\ProjectPolicy;
use App\Shared\Exception\NotFoundException;
use App\Shared\Exception\UnauthorizedException;
use App\Shared\Http\JsonResponder;
use App\Shared\Http\RequestAttributes;
use App\Users\User;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final class JobController
{
    public function __construct(
        private readonly AiJobRepository $jobs,
        private readonly ProjectRepository $projects,
        private readonly ProjectPolicy $policy,
        private readonly JobService $jobService,
        private readonly JsonResponder $json,
    ) {
    }

    /** @param array<string, string> $args */
    public function show(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $request->getAttribute(RequestAttributes::USER);
        if (!$user instanceof User) {
            throw new UnauthorizedException();
        }
        $job = $this->jobs->findByUuid($args['jobId'] ?? '') ?? throw new NotFoundException();
        if ($job->projectId === null) {
            if ($job->userId !== $user->id) {
                throw new NotFoundException();
            }
        } else {
            $project = $this->projects->findById($job->projectId) ?? throw new NotFoundException();
            if (!$this->policy->can($user, 'view', $project)) {
                throw new NotFoundException();
            }
        }

        return $this->json->success($response, $this->jobService->refresh($job)->toArray());
    }
}
