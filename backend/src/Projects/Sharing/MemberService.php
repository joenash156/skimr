<?php

declare(strict_types=1);

namespace App\Projects\Sharing;

use App\Notifications\Notifier;
use App\Projects\Project;
use App\Projects\ProjectRepository;
use App\Shared\Clock\Clock;
use App\Shared\Exception\ConflictException;
use App\Shared\Exception\ForbiddenException;
use App\Shared\Exception\InvalidTokenException;
use App\Shared\Exception\NotFoundException;
use App\Shared\Exception\ValidationException;
use App\Shared\Mail\Mailer;
use App\Users\NotificationPrefs;
use App\Users\User;
use App\Users\UserRepository;

/**
 * Sharing a project (spec F18): the owner invites by email as editor or viewer,
 * the invitee accepts with the emailed link while signed in to the account with
 * that address, and the owner can remove anyone at any time.
 */
final class MemberService
{
    public const INVITE_DAYS = 7;
    public const MAX_MEMBERS = 20;

    public function __construct(
        private readonly MemberRepository $members,
        private readonly ProjectRepository $projects,
        private readonly UserRepository $users,
        private readonly Mailer $mailer,
        private readonly SharingLinks $links,
        private readonly Clock $clock,
        private readonly Notifier $notifier,
    ) {
    }

    /** @return array{owner: array{name: string, email: string}, members: list<array<string, mixed>>} */
    public function list(Project $project): array
    {
        $owner = $this->users->findById($project->ownerId) ?? throw new NotFoundException();
        $now = $this->clock->now();

        return [
            'owner' => ['name' => self::name($owner), 'email' => $owner->email],
            'members' => array_map(static fn (Member $m): array => $m->toArray($now), $this->members->listForProject($project->id)),
        ];
    }

    /**
     * @return array{member: array<string, mixed>, invite_link: string}
     *
     * @throws ValidationException|ConflictException
     */
    public function invite(Project $project, User $owner, string $email, string $role): array
    {
        if ($email === mb_strtolower($owner->email)) {
            throw new ValidationException(['email' => 'sharing.errors.invite_self']);
        }
        $existing = $this->members->findByEmail($project->id, $email);
        if ($existing?->status === Member::STATUS_ACCEPTED) {
            throw new ConflictException('sharing.errors.already_member');
        }
        $invitee = $this->users->findByEmail($email);
        if ($invitee !== null && $this->members->isAcceptedMember($project->id, $invitee->id)) {
            throw new ConflictException('sharing.errors.already_member');
        }
        $resending = $existing !== null && $existing->status !== Member::STATUS_REVOKED;
        if (!$resending && $this->members->countActive($project->id) >= self::MAX_MEMBERS) {
            throw new ConflictException('sharing.errors.limit', ['max' => self::MAX_MEMBERS]);
        }

        $token = bin2hex(random_bytes(32));
        $expiresAt = $this->clock->now()->modify('+' . self::INVITE_DAYS . ' days');
        $uuid = $this->members->invite($project->id, $email, $role, hash('sha256', $token), $expiresAt, $existing);
        $link = $this->links->acceptInvite($token);

        if ($invitee === null || NotificationPrefs::wants($invitee, 'project_invite')) {
            $this->mailer->send('project_invite', $email, $invitee->locale ?? $project->language, [
                'first_name' => $invitee?->firstName,
                'inviter_name' => self::name($owner),
                'project_title' => $project->title,
                'role' => $role,
                'link' => $link,
                'expires_days' => self::INVITE_DAYS,
            ], true);
        }
        if ($invitee !== null) {
            $this->notifier->projectInvite($invitee, $project->title, self::name($owner), $role, $link);
        }

        $member = $this->members->findByUuid($project->id, $uuid) ?? throw new NotFoundException();

        return ['member' => $member->toArray($this->clock->now()), 'invite_link' => $link];
    }

    /** @throws NotFoundException */
    public function remove(Project $project, string $memberUuid): void
    {
        $member = $this->members->findByUuid($project->id, $memberUuid);
        if ($member === null || $member->status === Member::STATUS_REVOKED) {
            throw new NotFoundException();
        }
        $this->members->revoke($member);
    }

    /**
     * @throws InvalidTokenException unknown, used, expired, or the project is gone
     * @throws ForbiddenException signed in to another account than the invited one
     */
    public function accept(User $user, string $token): Project
    {
        $hash = hash('sha256', $token);
        $member = $this->members->findByTokenHash($hash);
        if ($member === null || $member->isExpired($this->clock->now())) {
            throw new InvalidTokenException();
        }
        $project = $this->projects->findById($member->projectId) ?? throw new InvalidTokenException();
        if ($project->ownerId === $user->id) {
            throw new InvalidTokenException();
        }
        if (mb_strtolower($user->email) !== mb_strtolower($member->email)) {
            throw new ForbiddenException('sharing.errors.wrong_account', ['email' => $member->email]);
        }
        if ($this->members->isAcceptedMember($project->id, $user->id)) {
            throw new ConflictException('sharing.errors.already_member');
        }
        if (!$this->members->accept($member, $user->id, $hash)) {
            throw new InvalidTokenException();
        }
        $this->notifier->memberJoined($project->ownerId, $project->uuid, $project->title, self::name($user), $member->role);

        return $this->projects->findByUuid($project->uuid, $user->id) ?? throw new InvalidTokenException();
    }

    private static function name(User $user): string
    {
        return trim($user->firstName . ' ' . $user->lastName);
    }
}
