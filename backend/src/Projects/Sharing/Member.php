<?php

declare(strict_types=1);

namespace App\Projects\Sharing;

/** One row of project_members: an invitation, or a member once accepted (F18). */
final class Member
{
    public const STATUS_INVITED = 'invited';
    public const STATUS_ACCEPTED = 'accepted';
    public const STATUS_REVOKED = 'revoked';

    public const ROLES = ['editor', 'viewer'];

    public function __construct(
        public readonly int $id,
        public readonly string $uuid,
        public readonly int $projectId,
        public readonly ?int $userId,
        public readonly string $email,
        public readonly ?string $name,
        public readonly string $role,
        public readonly string $status,
        public readonly ?\DateTimeImmutable $expiresAt,
        public readonly \DateTimeImmutable $invitedAt,
    ) {
    }

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        $name = trim((string) ($row['first_name'] ?? '') . ' ' . (string) ($row['last_name'] ?? ''));

        return new self(
            id: (int) $row['id'],
            uuid: (string) $row['uuid'],
            projectId: (int) $row['project_id'],
            userId: isset($row['user_id']) ? (int) $row['user_id'] : null,
            email: (string) ($row['user_email'] ?? $row['invited_email'] ?? ''),
            name: $name === '' ? null : $name,
            role: (string) $row['role'],
            status: (string) $row['status'],
            expiresAt: isset($row['invite_expires_at']) ? self::date((string) $row['invite_expires_at']) : null,
            invitedAt: self::date((string) $row['created_at']),
        );
    }

    public function isExpired(\DateTimeImmutable $now): bool
    {
        return $this->status === self::STATUS_INVITED && ($this->expiresAt === null || $this->expiresAt <= $now);
    }

    /** @return array<string, mixed> the contract's ProjectMember */
    public function toArray(\DateTimeImmutable $now): array
    {
        return [
            'id' => $this->uuid,
            'email' => $this->email,
            'name' => $this->status === self::STATUS_ACCEPTED ? $this->name : null,
            'role' => $this->role,
            'status' => $this->isExpired($now) ? 'expired' : $this->status,
            'invited_at' => $this->invitedAt->format(DATE_ATOM),
            'expires_at' => $this->status === self::STATUS_INVITED ? $this->expiresAt?->format(DATE_ATOM) : null,
        ];
    }

    private static function date(string $value): \DateTimeImmutable
    {
        return new \DateTimeImmutable($value, new \DateTimeZone('UTC'));
    }
}
