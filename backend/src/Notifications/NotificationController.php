<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Shared\Clock\Clock;
use App\Shared\Exception\UnauthorizedException;
use App\Shared\Exception\ValidationException;
use App\Shared\Http\JsonResponder;
use App\Shared\Http\RequestAttributes;
use App\Users\User;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Ramsey\Uuid\Uuid;

/** GET / PATCH /notifications (contract tag "Notifications", R5). Only ever the caller's own. */
final class NotificationController
{
    public function __construct(
        private readonly NotificationRepository $notifications,
        private readonly JsonResponder $json,
        private readonly Clock $clock,
    ) {
    }

    public function index(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user = self::user($request);
        $query = $request->getQueryParams();
        $page = max(1, (int) ($query['page'] ?? 1));
        $perPage = min(100, max(1, (int) ($query['per_page'] ?? 20)));
        $result = $this->notifications->page($user->id, ($query['unread'] ?? '0') === '1', $page, $perPage);

        return $this->json->success($response, $result['items'], [
            'page' => $page,
            'per_page' => $perPage,
            'total' => $result['total'],
            'unread' => $this->notifications->unreadCount($user->id),
        ]);
    }

    public function markRead(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user = self::user($request);
        $body = $request->getParsedBody();
        $ids = is_array($body) && array_key_exists('ids', $body) ? $body['ids'] : null;
        if ($ids !== null) {
            if (!is_array($ids) || !array_is_list($ids) || $ids === [] || count($ids) > 100) {
                throw new ValidationException(['ids' => 'validation.invalid']);
            }
            foreach ($ids as $id) {
                if (!is_string($id) || !Uuid::isValid($id)) {
                    throw new ValidationException(['ids' => 'validation.invalid']);
                }
            }
            $ids = array_map('strtolower', $ids);
        }
        $this->notifications->markRead($user->id, $ids, $this->clock->now());

        return $this->json->success($response, ['unread' => $this->notifications->unreadCount($user->id)]);
    }

    private static function user(ServerRequestInterface $request): User
    {
        $user = $request->getAttribute(RequestAttributes::USER);

        return $user instanceof User ? $user : throw new UnauthorizedException();
    }
}
