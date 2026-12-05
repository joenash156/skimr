<?php

declare(strict_types=1);

namespace App\Admin;

use App\Shared\Exception\NotFoundException;
use App\Shared\Exception\UnauthorizedException;
use App\Shared\Http\ClientIp;
use App\Shared\Http\Input;
use App\Shared\Http\JsonResponder;
use App\Shared\Http\RequestAttributes;
use App\Users\User;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Ramsey\Uuid\Uuid;

/**
 * /api/v1/admin/{admins,settings} (contract tag "Super admin", F12). The
 * route group lets only super admins in.
 */
final class SuperAdminController
{
    public function __construct(
        private readonly SuperAdminService $admins,
        private readonly SettingsService $settings,
        private readonly JsonResponder $json,
    ) {
    }

    public function admins(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return $this->json->success($response, $this->admins->list());
    }

    public function invite(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $in = Input::fromRequest($request);
        $input = [
            'first_name' => $in->requiredString('first_name', 80),
            'last_name' => $in->requiredString('last_name', 80),
            'email' => $in->email(),
        ];
        $in->validate();

        return $this->json->created($response, $this->admins->invite(self::actor($request), $input, ClientIp::of($request)));
    }

    /** @param array<string, string> $args */
    public function act(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $action = $args['action'] ?? '';
        $uuid = $args['userId'] ?? '';
        if (!in_array($action, SuperAdminService::ACTIONS, true) || !Uuid::isValid($uuid)) {
            throw new NotFoundException();
        }
        $in = Input::fromRequest($request);
        $reason = $in->requiredString('reason', 500, 3);
        $in->validate();

        return $this->json->success(
            $response,
            $this->admins->act(self::actor($request), strtolower($uuid), $action, trim($reason), ClientIp::of($request)),
        );
    }

    public function settings(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return $this->json->success($response, $this->settings->current());
    }

    public function updateSettings(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $body = $request->getParsedBody();

        return $this->json->success(
            $response,
            $this->settings->update(self::actor($request), is_array($body) ? $body : [], ClientIp::of($request)),
        );
    }

    private static function actor(ServerRequestInterface $request): User
    {
        $user = $request->getAttribute(RequestAttributes::USER);

        return $user instanceof User ? $user : throw new UnauthorizedException();
    }
}
