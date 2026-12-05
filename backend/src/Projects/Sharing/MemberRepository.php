<?php

declare(strict_types=1);

namespace App\Projects\Sharing;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;

/** SQL for project_members (F18). Removed members keep their row as `revoked`. */
final class MemberRepository
{
    private const SELECT = 'SELECT pm.*, u.first_name, u.last_name, u.email AS user_email
        FROM project_members pm
        LEFT JOIN users u ON u.id = pm.user_id';

    public function __construct(private readonly Connection $db)
    {
    }

    /** @return list<Member> invitations and members, oldest first; removed ones left out */
    public function listForProject(int $projectId): array
    {
        $rows = $this->db->fetchAllAssociative(
            self::SELECT . ' WHERE pm.project_id = ? AND pm.status <> ? ORDER BY pm.created_at, pm.id',
            [$projectId, Member::STATUS_REVOKED],
        );

        return array_map(static fn (array $row): Member => Member::fromRow($row), $rows);
    }

    public function countActive(int $projectId): int
    {
        return (int) $this->db->fetchOne(
            'SELECT COUNT(*) FROM project_members WHERE project_id = ? AND status <> ?',
            [$projectId, Member::STATUS_REVOKED],
        );
    }

    public function findByUuid(int $projectId, string $uuid): ?Member
    {
        if (!Uuid::isValid($uuid)) {
            return null;
        }
        $row = $this->db->fetchAssociative(
            self::SELECT . ' WHERE pm.project_id = ? AND pm.uuid = ?',
            [$projectId, strtolower($uuid)],
        );

        return $row === false ? null : Member::fromRow($row);
    }

    /** The row for this address: invited to it, or accepted by the account that has it now. */
    public function findByEmail(int $projectId, string $email): ?Member
    {
        $row = $this->db->fetchAssociative(
            self::SELECT . ' WHERE pm.project_id = ? AND (pm.invited_email = ? OR u.email = ?)
             ORDER BY pm.status = ? DESC LIMIT 1',
            [$projectId, $email, $email, Member::STATUS_ACCEPTED],
        );

        return $row === false ? null : Member::fromRow($row);
    }

    public function findByTokenHash(string $hash): ?Member
    {
        $row = $this->db->fetchAssociative(self::SELECT . ' WHERE pm.invite_token_hash = ?', [$hash]);

        return $row === false ? null : Member::fromRow($row);
    }

    public function isAcceptedMember(int $projectId, int $userId): bool
    {
        return $this->db->fetchOne(
            'SELECT 1 FROM project_members WHERE project_id = ? AND user_id = ? AND status = ?',
            [$projectId, $userId, Member::STATUS_ACCEPTED],
        ) !== false;
    }

    /** Creates an invitation, or sends a fresh one on an existing row (new role, token and expiry). */
    public function invite(int $projectId, string $email, string $role, string $tokenHash, \DateTimeImmutable $expiresAt, ?Member $existing): string
    {
        $values = [
            'invited_email' => $email,
            'role' => $role,
            'status' => Member::STATUS_INVITED,
            'user_id' => null,
            'invite_token_hash' => $tokenHash,
            'invite_expires_at' => self::format($expiresAt),
        ];
        if ($existing !== null) {
            $this->db->update('project_members', $values, ['id' => $existing->id]);

            return $existing->uuid;
        }
        $uuid = Uuid::uuid4()->toString();
        $this->db->insert('project_members', $values + ['uuid' => $uuid, 'project_id' => $projectId]);

        return $uuid;
    }

    /** Only succeeds once: the row must still hold this token. */
    public function accept(Member $member, int $userId, string $tokenHash): bool
    {
        return $this->db->executeStatement(
            'UPDATE project_members SET status = ?, user_id = ?, invite_token_hash = NULL, invite_expires_at = NULL
             WHERE id = ? AND invite_token_hash = ? AND status = ?',
            [Member::STATUS_ACCEPTED, $userId, $member->id, $tokenHash, Member::STATUS_INVITED],
        ) === 1;
    }

    public function revoke(Member $member): void
    {
        $this->db->update('project_members', [
            'status' => Member::STATUS_REVOKED,
            'user_id' => null,
            'invite_token_hash' => null,
            'invite_expires_at' => null,
        ], ['id' => $member->id]);
    }

    private static function format(\DateTimeImmutable $at): string
    {
        return $at->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.v');
    }
}
