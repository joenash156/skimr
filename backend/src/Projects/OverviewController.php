<?php

declare(strict_types=1);

namespace App\Projects;

use App\Shared\Exception\UnauthorizedException;
use App\Shared\Http\JsonResponder;
use App\Shared\Http\RequestAttributes;
use App\Users\User;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/** GET /api/v1/me/overview: the Overview page's stat cards and charts. */
final class OverviewController
{
    public function __construct(
        private readonly OverviewRepository $overview,
        private readonly JsonResponder $json,
    ) {
    }

    public function show(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user = $request->getAttribute(RequestAttributes::USER);
        if (!$user instanceof User) {
            throw new UnauthorizedException();
        }

        return $this->json->success($response, $this->overview->forUser($user->id));
    }
}
