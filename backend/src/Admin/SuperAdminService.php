<?php

declare(strict_types=1);

namespace App\Admin;

use App\Auth\AuthLinks;
use App\Auth\AuthService;
use App\Auth\InviteService;
use App\Auth\Token\TokenType;
use App\Auth\Token\UserTokenService;
use App\Security\Audit\AuditEvent;
use App\Security\Audit\AuditLogger;
use App\Security\RolePolicy;
use App\Shared\Clock\Clock;
use App\Shared\Exception\ConflictException;
use App\Shared\Exception\NotFoundException;
use App\Shared\Mail\Mailer;
use App\Users\User;
use App\Users\UserRepository;

/**
 * The super admin's Admins section (spec 4, 5.4, F12): invite admins and
 * resend, suspend, reactivate, delete or demote them. The route group lets
 * only super admins in; RolePolicy still guards self-actions and the last
 * super admin. Every action needs a reason and writes an audit row.
 */
final class SuperAdminService
{
    public const ACTIONS = ['resend', 'suspend', 'reactivate', 'delete', 'demote'];

    public function __construct(
        private readonly AdminUserRepository $admin,
        private readonly UserRepository $users,
        private readonly UserTokenService $tokens,
        private readonly AuthLinks $links,
        private readonly AuthService $auth,
        private readonly RolePolicy $policy,
        private readonly Mailer $mailer,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {
    }

    /** @return list<array<string, mixed>> */
    public function list(): array
    {
        return $this->admin->adminAccounts();
    }

    /**
     * @param array{first_name: string, last_name: string, email: string} $input
     * @return array<string, mixed> the `AdminAccount` shape
     */
    public function invite(User $actor, array $input, ?string $ip = null): array
    {
        if ($this->users->emailExists($input['email'])) {
            throw new ConflictException('auth.errors.email_taken');
        }
        $user = $this->users->create([
            'first_name' => $input['first_name'],
            'last_name' => $input['last_name'],
            'email' => $input['email'],
            'role' => User::ROLE_ADMIN,
            'status' => User::STATUS_INVITED,
            'locale' => $actor->locale,
            'invited_by' => $actor->id,
        ]);
        $this->sendInvite($user);
        $this->audit->log($actor, AuditEvent::SUPERADMIN_ADMIN_INVITED, 'user', $user->uuid, null, ['email' => $user->email], $ip);

        return $this->admin->adminAccount($user->id) ?? throw new NotFoundException();
    }

    /** @return array<string, mixed> the `AdminAccount` shape, after the action */
    public function act(User $actor, string $uuid, string $action, string $reason, ?string $ip = null): array
    {
        $target = $this->admin->findByUuid($uuid);
        if ($target === null || !$target->isAdmin()) {
            // Users are managed through /admin/users.
            throw new NotFoundException();
        }

        switch ($action) {
            case 'resend':
                $this->policy->assertCanActOn($actor, $target, RolePolicy::ACTION_VIEW, $ip);
                $this->expect($target, [User::STATUS_INVITED]);
                $this->sendInvite($target);
                $this->audit->log($actor, AuditEvent::SUPERADMIN_ADMIN_INVITE_RESENT, 'user', $target->uuid, $reason, [], $ip);
                break;
            case 'suspend':
                $this->policy->assertCanActOn($actor, $target, RolePolicy::ACTION_SUSPEND, $ip);
                $this->expect($target, [User::STATUS_ACTIVE]);
                $this->users->update($target->id, ['status' => User::STATUS_SUSPENDED]);
                $this->auth->signOutEverywhere($target);
                $this->audit->log($actor, AuditEvent::SUPERADMIN_ADMIN_SUSPENDED, 'user', $target->uuid, $reason, [], $ip);
                break;
            case 'reactivate':
                $this->policy->assertCanActOn($actor, $target, RolePolicy::ACTION_REACTIVATE, $ip);
                $this->expect($target, [User::STATUS_SUSPENDED]);
                $this->users->update($target->id, ['status' => User::STATUS_ACTIVE, 'failed_login_count' => 0, 'locked_until' => null]);
                $this->audit->log($actor, AuditEvent::SUPERADMIN_ADMIN_REACTIVATED, 'user', $target->uuid, $reason, [], $ip);
                break;
            case 'delete':
                $this->policy->assertCanActOn($actor, $target, RolePolicy::ACTION_DELETE, $ip);
                $this->expect($target, [User::STATUS_ACTIVE, User::STATUS_SUSPENDED, User::STATUS_INVITED]);
                $this->users->update($target->id, ['status' => User::STATUS_DELETED, 'deleted_at' => $this->clock->now()]);
                $this->tokens->revoke($target->id, TokenType::ADMIN_INVITE);
                $this->auth->signOutEverywhere($target);
                $this->audit->log($actor, AuditEvent::SUPERADMIN_ADMIN_DELETED, 'user', $target->uuid, $reason, [], $ip);
                break;
            case 'demote':
                $this->policy->assertCanActOn($actor, $target, RolePolicy::ACTION_CHANGE_ROLE, $ip);
                $this->expect($target, [User::STATUS_ACTIVE, User::STATUS_SUSPENDED]);
                $this->users->update($target->id, ['role' => User::ROLE_USER]);
                $this->auth->signOutEverywhere($target);
                $this->audit->log($actor, AuditEvent::SUPERADMIN_ADMIN_DEMOTED, 'user', $target->uuid, $reason, ['from' => $target->role], $ip);
                break;
            default:
                throw new NotFoundException();
        }

        return $this->admin->adminAccount($target->id) ?? throw new NotFoundException();
    }

    /** A new 24-hour link; issuing it revokes the previous one (spec 4, step 5). */
    private function sendInvite(User $user): void
    {
        $token = $this->tokens->issue($user->id, TokenType::ADMIN_INVITE, InviteService::TTL);
        $this->mailer->send('admin_invite', $user->email, $user->locale, [
            'first_name' => $user->firstName,
            'link' => $this->links->acceptInvite($token),
            'expires_hours' => intdiv(InviteService::TTL, 3600),
        ]);
    }

    /** @param list<string> $statuses */
    private function expect(User $user, array $statuses): void
    {
        if (!in_array($user->status, $statuses, true)) {
            throw AdminException::invalidState($user->status);
        }
    }
}
