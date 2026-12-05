<?php

declare(strict_types=1);

namespace App\Research;

use App\Shared\Exception\HttpException;

/** The research endpoints' own error codes (docs/api/openapi.yaml, tag Research). */
final class ResearchException extends HttpException
{
    public static function jobRunning(): self
    {
        return new self(409, 'JOB_RUNNING', 'research.errors.job_running');
    }

    public static function themesRequired(): self
    {
        return new self(409, 'THEMES_REQUIRED', 'research.errors.themes_required');
    }

    public static function notEnoughSources(): self
    {
        return new self(422, 'NOT_ENOUGH_SOURCES', 'research.errors.not_enough_sources');
    }

    public static function aiUnavailable(): self
    {
        return new self(503, 'AI_UNAVAILABLE', 'research.errors.ai_unavailable');
    }
}
