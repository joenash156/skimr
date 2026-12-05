<?php

declare(strict_types=1);

namespace App\Admin;

use App\Auth\AuthService;
use App\Auth\EmailVerificationService;
use App\Security\Audit\AuditEvent;
use App\Security\Audit\AuditLogger;
use App\Security\RolePolicy;
use App\Shared\Clock\Clock;
use App\Shared\Exception\NotFoundException;
use App\Shared\Mail\Mailer;
use App\Users\User;
use App\Users\UserRepository;

/**
 * The admin console's user actions (spec 5.4, F12). Every action is checked
 * by RolePolicy (admins act on `user` accounts only, nobody on themselves, the
 * last super admin is protected), needs a reason and writes an audit row.
 */
final class AdminUserService
{
    public const ACTIONS = ['suspend', 'reactivate', 'delete', 'reset-quota', 'resend-verification'];

    private const ACTIVITY = [
        'auth.login.success' => 'signed_in',
        AuditEvent::ADMIN_USER_SUSPENDED => 'suspended',
        AuditEvent::ADMIN_USER_REACTIVATED => 'reactivated',
        AuditEvent::ADMIN_USER_DELETED => 'user_deleted',
        AuditEvent::USER_ACCOUNT_DELETED => 'user_deleted',
        AuditEvent::ADMIN_USER_QUOTA_RESET => 'quota_reset',
        AuditEvent::ADMIN_USER_VERIFICATION_RESENT => 'verification_resent',
    ];

    public function __construct(
        private readonly AdminUserRepository $admin,
        private readonly UserRepository $users,
        private readonly RolePolicy $policy,
        private readonly AuthService $auth,
        private readonly EmailVerificationService $verification,
        private readonly Mailer $mailer,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {
    }

    /** @return array<string, mixed> the `AdminUserDetail` shape */
    public function detail(User $actor, string $uuid, ?string $ip = null): array
    {
        $user = $this->admin->findByUuid($uuid) ?? throw new NotFoundException();
        $this->policy->assertCanActOn($actor, $user, RolePolicy::ACTION_VIEW, $ip);

        return $this->present($user);
    }

    /** @return array<string, mixed> the `AdminUserDetail` shape, after the action */
    public function act(User $actor, string $uuid, string $action, string $reason, ?string $ip = null): array
    {
        $user = $this->admin->findByUuid($uuid) ?? throw new NotFoundException();
        $now = $this->clock->now();
        switch ($action) {
            case 'suspend':
                $this->policy->assertCanActOn($actor, $user, RolePolicy::ACTION_SUSPEND, $ip);
                $this->expect($user, [User::STATUS_ACTIVE, User::STATUS_PENDING_VERIFICATION]);
                $this->users->update($user->id, ['status' => User::STATUS_SUSPENDED]);
                $this->auth->signOutEverywhere($user);
                $this->audit->log($actor, AuditEvent::ADMIN_USER_SUSPENDED, 'user', $user->uuid, $reason, [], $ip);
                $this->mailer->send('account_suspended', $user->email, $user->locale, [
                    'first_name' => $user->firstName,
                    'at' => $now->format(DATE_ATOM),
                    'reason' => $reason,
                ]);
                break;
            case 'reactivate':
                $this->policy->assertCanActOn($actor, $user, RolePolicy::ACTION_REACTIVATE, $ip);
                $this->expect($user, [User::STATUS_SUSPENDED]);
                $this->users->update($user->id, [
                    'status' => $user->emailVerifiedAt === null ? User::STATUS_PENDING_VERIFICATION : User::STATUS_ACTIVE,
                    'failed_login_count' => 0,
                    'locked_until' => null,
                ]);
                $this->audit->log($actor, AuditEvent::ADMIN_USER_REACTIVATED, 'user', $user->uuid, $reason, [], $ip);
                $this->mailer->send('account_reactivated', $user->email, $user->locale, [
                    'first_name' => $user->firstName,
                    'at' => $now->format(DATE_ATOM),
                ]);
                break;
            case 'delete':
                $this->policy->assertCanActOn($actor, $user, RolePolicy::ACTION_DELETE, $ip);
                $this->expect($user, [User::STATUS_ACTIVE, User::STATUS_PENDING_VERIFICATION, User::STATUS_SUSPENDED, User::STATUS_INVITED]);
                // Same soft delete as "Delete my account": gone at once, purged after 30 days.
                $this->users->update($user->id, ['status' => User::STATUS_DELETED, 'deleted_at' => $now]);
                $this->auth->signOutEverywhere($user);
                $this->audit->log($actor, AuditEvent::ADMIN_USER_DELETED, 'user', $user->uuid, $reason, [], $ip);
                break;
            case 'reset-quota':
                $this->policy->assertCanActOn($actor, $user, RolePolicy::ACTION_RESET_QUOTA, $ip);
                $this->expect($user, [User::STATUS_ACTIVE, User::STATUS_PENDING_VERIFICATION, User::STATUS_SUSPENDED, User::STATUS_INVITED]);
                $this->admin->resetDailyCounters($user->id, $now);
                $this->audit->log($actor, AuditEvent::ADMIN_USER_QUOTA_RESET, 'user', $user->uuid, $reason, [], $ip);
                break;
            case 'resend-verification':
                $this->policy->assertCanActOn($actor, $user, RolePolicy::ACTION_VIEW, $ip);
                $this->expect($user, [User::STATUS_PENDING_VERIFICATION]);
                $this->verification->send($user);
                $this->audit->log($actor, AuditEvent::ADMIN_USER_VERIFICATION_RESENT, 'user', $user->uuid, $reason, [], $ip);
                break;
            default:
                throw new NotFoundException();
        }

        return $this->present($this->admin->findByUuid($user->uuid) ?? $user);
    }

    /** @param list<string> $statuses */
    private function expect(User $user, array $statuses): void
    {
        if (!in_array($user->status, $statuses, true)) {
            throw AdminException::invalidState($user->status);
        }
    }

    /** @return array<string, mixed> */
    private function present(User $user): array
    {
        $summary = $this->admin->summaryOf($user->id) ?? throw new NotFoundException();
        $activity = [];
        foreach ($this->admin->auditTrail($user, 48) as $row) {
            if (isset(self::ACTIVITY[$row['action']])) {
                $activity[] = [
                    'id' => 'audit-' . $row['id'],
                    'type' => self::ACTIVITY[$row['action']],
                    'actor_role' => $row['actor_role'] ?? $user->role,
                    'created_at' => AdminUserRepository::iso($row['created_at']),
                    'reason' => $row['reason'],
                ];
            }
        }
        if ($user->emailVerifiedAt !== null) {
            $activity[] = ['id' => 'verified', 'type' => 'email_verified', 'actor_role' => $user->role, 'created_at' => $user->emailVerifiedAt->setTimezone(new \DateTimeZone('UTC'))->format(DATE_ATOM), 'reason' => null];
        }
        $activity[] = ['id' => 'created', 'type' => 'account_created', 'actor_role' => $user->role, 'created_at' => $summary['created_at'], 'reason' => null];
        usort($activity, static fn (array $a, array $b): int => strcmp($b['created_at'], $a['created_at']));

        return $summary + [
            'phone' => $user->phone,
            'institution' => $user->institution,
            'discipline' => $user->discipline,
            'usage' => $this->admin->usage($user->id, $this->clock->now()),
            'activity' => array_slice($activity, 0, 50),
        ];
    }
}
