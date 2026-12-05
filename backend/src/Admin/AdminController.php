<?php

declare(strict_types=1);

namespace App\Admin;

use App\Shared\Clock\Clock;
use App\Shared\Exception\NotFoundException;
use App\Shared\Exception\UnauthorizedException;
use App\Shared\Exception\ValidationException;
use App\Shared\Http\ClientIp;
use App\Shared\Http\Input;
use App\Shared\Http\JsonResponder;
use App\Shared\Http\RequestAttributes;
use App\Users\User;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Ramsey\Uuid\Uuid;

/**
 * /api/v1/admin/{users,stats,audit-logs} (contract tag "Admin", F12). The
 * route group lets only admins and super admins in; RolePolicy decides who
 * may act on whom.
 */
final class AdminController
{
    public function __construct(
        private readonly AdminUserRepository $admin,
        private readonly AdminUserService $service,
        private readonly AdminStatsRepository $stats,
        private readonly AuditLogRepository $audit,
        private readonly JsonResponder $json,
        private readonly Clock $clock,
    ) {
    }

    public function users(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $actor = self::actor($request);
        $query = $request->getQueryParams();
        [$page, $perPage] = self::paging($query, 20);
        $errors = [];
        $status = self::enum($query, 'status', [User::STATUS_PENDING_VERIFICATION, User::STATUS_ACTIVE, User::STATUS_INVITED, User::STATUS_SUSPENDED, User::STATUS_DELETED], $errors);
        $role = self::enum($query, 'role', User::ROLES, $errors);
        $sort = self::enum($query, 'sort', ['newest', 'oldest'], $errors);
        $q = self::text($query, 'q', 100, $errors);
        if ($errors !== []) {
            throw new ValidationException($errors);
        }
        $result = $this->admin->page(
            ['q' => $q, 'status' => $status, 'role' => $role, 'oldest_first' => $sort === 'oldest'],
            !$actor->isSuperAdmin(),
            $page,
            $perPage,
        );

        return $this->json->paginated($response, $result['items'], $page, $perPage, $result['total']);
    }

    /** @param array<string, string> $args */
    public function user(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        return $this->json->success($response, $this->service->detail(self::actor($request), self::uuid($args), ClientIp::of($request)));
    }

    /** @param array<string, string> $args */
    public function act(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $action = $args['action'] ?? '';
        if (!in_array($action, AdminUserService::ACTIONS, true)) {
            throw new NotFoundException();
        }
        $in = Input::fromRequest($request);
        $reason = $in->requiredString('reason', 500, 3);
        $in->validate();

        return $this->json->success($response, $this->service->act(self::actor($request), self::uuid($args), $action, trim($reason), ClientIp::of($request)));
    }

    public function stats(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $days = (string) ($request->getQueryParams()['days'] ?? '30');
        if (!in_array($days, ['7', '30', '90'], true)) {
            throw new ValidationException(['days' => 'validation.invalid']);
        }

        return $this->json->success($response, $this->stats->stats((int) $days, $this->clock->now()));
    }

    public function auditLogs(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $actor = self::actor($request);
        $query = $request->getQueryParams();
        [$page, $perPage] = self::paging($query, 50);
        $result = $this->audit->page(self::auditFilters($query), $actor->isSuperAdmin() ? null : $actor->id, $page, $perPage);

        return $this->json->paginated($response, $result['items'], $page, $perPage, $result['total']);
    }

    public function exportAuditLogs(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $actor = self::actor($request);
        $rows = $this->audit->export(self::auditFilters($request->getQueryParams()), $actor->isSuperAdmin() ? null : $actor->id);
        $out = fopen('php://temp', 'r+');
        if ($out === false) {
            throw new \RuntimeException('No memory stream for the CSV.');
        }
        fputcsv($out, ['created_at', 'action', 'actor_email', 'actor_role', 'target_type', 'target_id', 'reason', 'ip', 'meta'], ',', '"', '');
        foreach ($rows as $row) {
            fputcsv($out, array_map(self::cell(...), [
                $row['created_at'],
                $row['action'],
                $row['actor']['email'] ?? '',
                $row['actor']['role'] ?? '',
                $row['target_type'] ?? '',
                $row['target_id'] ?? '',
                $row['reason'] ?? '',
                $row['ip'] ?? '',
                $row['meta'] === null ? '' : json_encode($row['meta'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            ]), ',', '"', '');
        }
        rewind($out);
        $response->getBody()->write((string) stream_get_contents($out));
        fclose($out);

        return $response
            ->withHeader('Content-Type', 'text/csv; charset=UTF-8')
            ->withHeader('Content-Disposition', 'attachment; filename="audit-log.csv"')
            ->withHeader('Cache-Control', 'no-store');
    }

    /** Spreadsheets run cells that start with = + - @ as formulas; a quote makes them text. */
    private static function cell(mixed $value): string
    {
        $text = (string) $value;

        return preg_match('/^[=+\-@\t\r]/', $text) === 1 ? "'" . $text : $text;
    }

    /**
     * @param array<string, mixed> $query
     * @return array{actor: ?string, action: ?string, target: ?string, from: ?string, to: ?string}
     */
    private static function auditFilters(array $query): array
    {
        $errors = [];
        $filters = [
            'actor' => self::text($query, 'actor', 254, $errors),
            'action' => self::text($query, 'action', 64, $errors),
            'target' => self::text($query, 'target', 100, $errors),
            'from' => self::date($query, 'from', $errors),
            'to' => self::date($query, 'to', $errors),
        ];
        if ($errors !== []) {
            throw new ValidationException($errors);
        }

        return $filters;
    }

    /**
     * @param array<string, mixed> $query
     * @return array{0: int, 1: int}
     */
    private static function paging(array $query, int $default): array
    {
        return [
            max(1, (int) ($query['page'] ?? 1)),
            min(100, max(1, (int) ($query['per_page'] ?? $default))),
        ];
    }

    /**
     * @param array<string, mixed> $query
     * @param list<string> $allowed
     * @param array<string, string> $errors
     */
    private static function enum(array $query, string $field, array $allowed, array &$errors): ?string
    {
        $value = $query[$field] ?? null;
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_string($value) || !in_array($value, $allowed, true)) {
            $errors[$field] = 'validation.invalid';

            return null;
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $query
     * @param array<string, string> $errors
     */
    private static function text(array $query, string $field, int $max, array &$errors): ?string
    {
        $value = $query[$field] ?? null;
        if (!is_string($value) || trim($value) === '') {
            return null;
        }
        if (mb_strlen($value) > $max) {
            $errors[$field] = 'validation.too_long';

            return null;
        }

        return trim($value);
    }

    /**
     * @param array<string, mixed> $query
     * @param array<string, string> $errors
     */
    private static function date(array $query, string $field, array &$errors): ?string
    {
        $value = $query[$field] ?? null;
        if (!is_string($value) || $value === '') {
            return null;
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if ($date === false || $date->format('Y-m-d') !== $value) {
            $errors[$field] = 'validation.invalid';

            return null;
        }

        return $value;
    }

    /** @param array<string, string> $args */
    private static function uuid(array $args): string
    {
        $uuid = $args['userId'] ?? '';

        return Uuid::isValid($uuid) ? strtolower($uuid) : throw new NotFoundException();
    }

    private static function actor(ServerRequestInterface $request): User
    {
        $user = $request->getAttribute(RequestAttributes::USER);

        return $user instanceof User ? $user : throw new UnauthorizedException();
    }
}
