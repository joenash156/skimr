<?php

declare(strict_types=1);

namespace App\Projects;

use App\Security\ProjectPolicy;
use App\Shared\Clock\Clock;
use App\Shared\Exception\NotFoundException;
use App\Shared\Settings\QuotaLimits;
use App\Users\User;
use Doctrine\DBAL\Connection;

final class UsageRepository
{
    private const COUNTERS = ['ai_requests', 'chat_messages', 'links_added', 'ocr_fallback_pages', 'bytes_uploaded'];

    public function __construct(
        private readonly Connection $db,
        private readonly Clock $clock,
        private readonly ProjectPolicy $policy,
        private readonly QuotaLimits $limits,
    ) {
    }

    public function sourceCountForProject(User $user, Project $project): int
    {
        $this->assertProjectAccess($user, $project, 'edit');

        return (int) $this->db->fetchOne(
            'SELECT COUNT(*) FROM sources WHERE project_id = :project',
            ['project' => $project->id],
        );
    }

    public function sourceCountForUser(User $user): int
    {
        return (int) $this->db->fetchOne(
            'SELECT COUNT(*) FROM sources WHERE added_by = :user',
            ['user' => $user->id],
        );
    }

    public function storageBytesForUser(User $user): int
    {
        return (int) $this->db->fetchOne(
            'SELECT COALESCE(SUM(sf.bytes), 0)
             FROM source_files sf
             INNER JOIN sources s ON s.id = sf.source_id
             WHERE s.added_by = :user',
            ['user' => $user->id],
        );
    }

    /** @return array{ai_requests: int, links_added: int, ocr_fallback_pages: int} */
    public function countersFor(User $user): array
    {
        $row = $this->db->fetchAssociative(
            'SELECT ai_requests, links_added, ocr_fallback_pages
             FROM usage_counters WHERE user_id = :user AND day = :day',
            ['user' => $user->id, 'day' => $this->today()],
        );

        return [
            'ai_requests' => (int) ($row['ai_requests'] ?? 0),
            'links_added' => (int) ($row['links_added'] ?? 0),
            'ocr_fallback_pages' => (int) ($row['ocr_fallback_pages'] ?? 0),
        ];
    }

    /** @return array<string, mixed> */
    public function usageFor(User $user): array
    {
        $counters = $this->countersFor($user);
        $midnight = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->setTime(0, 0)->modify('+1 day');

        return [
            'ai_requests' => ['used' => $counters['ai_requests'], 'limit' => $this->limits->get('ai_requests_per_day')],
            'links_added' => ['used' => $counters['links_added'], 'limit' => $this->limits->get('links_per_day')],
            'ocr_fallback_pages' => ['used' => $counters['ocr_fallback_pages'], 'limit' => $this->limits->get('ocr_pages_per_day')],
            'sources' => ['used' => $this->sourceCountForUser($user), 'limit' => $this->limits->get('sources_per_user')],
            'storage_bytes' => ['used' => $this->storageBytesForUser($user), 'limit' => $this->limits->storageBytes()],
            'resets_at' => $midnight->format(DATE_ATOM),
        ];
    }

    public function increment(User $user, string $column, int $amount = 1): void
    {
        if (!in_array($column, self::COUNTERS, true) || $amount < 1) {
            throw new \InvalidArgumentException('Unknown usage counter or invalid increment.');
        }

        $this->db->executeStatement(
            'INSERT INTO usage_counters (user_id, day, ' . $column . ')
             VALUES (:user, :day, :amount)
             ON DUPLICATE KEY UPDATE ' . $column . ' = ' . $column . ' + VALUES(' . $column . ')',
            ['user' => $user->id, 'day' => $this->today(), 'amount' => $amount],
        );
    }

    private function assertProjectAccess(User $user, Project $project, string $ability): void
    {
        if (!$this->policy->can($user, $ability, $project)) {
            throw new NotFoundException();
        }
    }

    private function today(): string
    {
        return $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d');
    }
}
