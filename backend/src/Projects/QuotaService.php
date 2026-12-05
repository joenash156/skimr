<?php

declare(strict_types=1);

namespace App\Projects;

use App\Shared\Exception\QuotaExceededException;
use App\Users\User;

final class QuotaService
{
    public function __construct(
        private readonly UsageRepository $usage,
    ) {
    }

    public function assert(User $user, string $kind, ?Project $project = null, int $amount = 0): void
    {
        $counters = $this->usage->countersFor($user);
        switch ($kind) {
            case 'source':
                if ($project === null) {
                    throw new \InvalidArgumentException('A project is required for the source quota.');
                }
                if (
                    $this->usage->sourceCountForProject($user, $project) >= 30
                    || $this->usage->sourceCountForUser($user) >= 100
                    || $this->usage->storageBytesForUser($user) + $amount > 209715200
                ) {
                    throw new QuotaExceededException(86400);
                }
                return;
            case 'storage':
                if ($this->usage->storageBytesForUser($user) + $amount > 209715200) {
                    throw new QuotaExceededException(86400);
                }
                return;
            case 'ai_requests':
                if ($counters['ai_requests'] >= 40) {
                    throw new QuotaExceededException(86400);
                }
                return;
            case 'links_added':
                if ($counters['links_added'] >= 30) {
                    throw new QuotaExceededException(86400);
                }
                return;
            case 'ocr_fallback_pages':
                if ($counters['ocr_fallback_pages'] >= 10) {
                    throw new QuotaExceededException(86400);
                }
                return;
            default:
                throw new \InvalidArgumentException('Unknown quota kind.');
        }
    }

    public function increment(User $user, string $column, int $amount = 1): void
    {
        $this->usage->increment($user, $column, $amount);
    }
}
