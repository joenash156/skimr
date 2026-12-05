<?php

declare(strict_types=1);

namespace App\Projects;

use App\Shared\Exception\QuotaExceededException;
use App\Shared\Settings\QuotaLimits;
use App\Users\User;

final class QuotaService
{
    public function __construct(
        private readonly UsageRepository $usage,
        private readonly QuotaLimits $limits,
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
                    $this->usage->sourceCountForProject($user, $project) >= $this->limits->get('sources_per_project')
                    || $this->usage->sourceCountForUser($user) >= $this->limits->get('sources_per_user')
                    || $this->usage->storageBytesForUser($user) + $amount > $this->limits->storageBytes()
                ) {
                    throw new QuotaExceededException(86400);
                }
                return;
            case 'storage':
                if ($this->usage->storageBytesForUser($user) + $amount > $this->limits->storageBytes()) {
                    throw new QuotaExceededException(86400);
                }
                return;
            case 'ai_requests':
                if ($counters['ai_requests'] >= $this->limits->get('ai_requests_per_day')) {
                    throw new QuotaExceededException(86400);
                }
                return;
            case 'links_added':
                if ($counters['links_added'] >= $this->limits->get('links_per_day')) {
                    throw new QuotaExceededException(86400);
                }
                return;
            case 'ocr_fallback_pages':
                if ($counters['ocr_fallback_pages'] >= $this->limits->get('ocr_pages_per_day')) {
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
