<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Ai\Job;
use App\Projects\ProjectRepository;
use App\Shared\Clock\Clock;
use App\Shared\Mail\Mailer;
use App\Users\NotificationPrefs;
use App\Users\User;
use App\Users\UserRepository;
use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Creates in-app notifications and sends the matching optional emails
 * (spec 15.2). The in-app notification is always created; the email follows
 * the user's notification_prefs and the daily email budget. A notification
 * must never break the request that caused it, so failures are only logged.
 */
final class Notifier
{
    public const SOURCES_READY = 'sources_ready';
    public const SYNTHESIS_READY = 'synthesis_ready';
    public const PROJECT_INVITE = 'project_invite';
    public const MEMBER_JOINED = 'member_joined';

    private const LISTED_SOURCES = 20;

    public function __construct(
        private readonly NotificationRepository $notifications,
        private readonly SourceBatchRepository $batches,
        private readonly ProjectRepository $projects,
        private readonly UserRepository $users,
        private readonly Mailer $mailer,
        private readonly Connection $db,
        private readonly Clock $clock,
        private readonly LoggerInterface $logger,
        private readonly string $appUrl,
    ) {
    }

    /** Called once when a job reaches succeeded, failed or cancelled. */
    public function jobFinished(Job $job): void
    {
        try {
            match ($job->type) {
                'extract_source' => $this->sourceFinished($job),
                'synthesize' => $job->status === 'succeeded' ? $this->synthesisReady($job) : null,
                default => null,
            };
        } catch (Throwable $exception) {
            $this->logger->warning('A notification could not be created.', ['job_id' => $job->uuid, 'exception' => $exception]);
        }
    }

    /** A registered user was invited to a project (F18); the email is sent by the sharing service. */
    public function projectInvite(User $invitee, string $projectTitle, string $inviterName, string $role, string $link): void
    {
        $this->safely(fn () => $this->notifications->create($invitee->id, self::PROJECT_INVITE, [
            'project_id' => null,
            'project_title' => $projectTitle,
            'inviter_name' => $inviterName,
            'role' => $role,
            'link' => $link,
        ], $this->clock->now()));
    }

    /** Someone accepted the owner's invitation (F18). In-app only. */
    public function memberJoined(int $ownerId, string $projectUuid, string $projectTitle, string $memberName, string $role): void
    {
        $this->safely(fn () => $this->notifications->create($ownerId, self::MEMBER_JOINED, [
            'project_id' => $projectUuid,
            'project_title' => $projectTitle,
            'member_name' => $memberName,
            'role' => $role,
        ], $this->clock->now()));
    }

    private function sourceFinished(Job $job): void
    {
        if ($job->projectId === null) {
            return;
        }
        $sources = $this->batches->claimFinished($job->userId, $job->projectId, $this->clock->now());
        $user = $this->users->findById($job->userId);
        $project = $this->projects->findById($job->projectId);
        if ($sources === [] || $user === null || $project === null) {
            return;
        }
        $ready = count(array_filter($sources, static fn (array $source): bool => in_array($source['status'], ['ready', 'abstract_only'], true)));
        $failed = count($sources) - $ready;
        $listed = array_slice($sources, 0, self::LISTED_SOURCES);
        $this->notifications->create($user->id, self::SOURCES_READY, [
            'project_id' => $project->uuid,
            'project_title' => $project->title,
            'ready' => $ready,
            'failed' => $failed,
            'sources' => $listed,
        ], $this->clock->now());

        if (NotificationPrefs::wants($user, 'processing_done')) {
            $this->mailer->send(self::SOURCES_READY, $user->email, $user->locale, [
                'first_name' => $user->firstName,
                'project_title' => $project->title,
                'ready' => $ready,
                'failed' => $failed,
                'sources' => array_map(static fn (array $source): array => [
                    'title' => $source['title'],
                    'ok' => in_array($source['status'], ['ready', 'abstract_only'], true),
                ], $listed),
                'more' => count($sources) - count($listed),
                'link' => $this->appUrl . '/app/projects/' . $project->uuid . '/sources',
            ], true);
        }
    }

    private function synthesisReady(Job $job): void
    {
        if ($job->projectId === null) {
            return;
        }
        $user = $this->users->findById($job->userId);
        $project = $this->projects->findById($job->projectId);
        $synthesis = $this->db->fetchAssociative(
            'SELECT uuid, version FROM syntheses WHERE project_id = ? ORDER BY version DESC LIMIT 1',
            [$job->projectId],
        );
        if ($user === null || $project === null || $synthesis === false) {
            return;
        }
        $this->notifications->create($user->id, self::SYNTHESIS_READY, [
            'project_id' => $project->uuid,
            'project_title' => $project->title,
            'synthesis_id' => (string) $synthesis['uuid'],
            'version' => (int) $synthesis['version'],
        ], $this->clock->now());

        if (NotificationPrefs::wants($user, 'report_ready')) {
            $this->mailer->send(self::SYNTHESIS_READY, $user->email, $user->locale, [
                'first_name' => $user->firstName,
                'project_title' => $project->title,
                'version' => (int) $synthesis['version'],
                'link' => $this->appUrl . '/app/projects/' . $project->uuid . '/synthesis',
            ], true);
        }
    }

    private function safely(\Closure $create): void
    {
        try {
            $create();
        } catch (Throwable $exception) {
            $this->logger->warning('A notification could not be created.', ['exception' => $exception]);
        }
    }
}
