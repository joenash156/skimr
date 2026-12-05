<?php

declare(strict_types=1);

namespace App\Discovery;

use App\Shared\Exception\HttpException;

/** The discovery endpoints' own error codes (docs/api/openapi.yaml, tag Discovery). */
final class DiscoveryException extends HttpException
{
    public static function unavailable(): self
    {
        return new self(503, 'DISCOVERY_UNAVAILABLE', 'discover.errors.unavailable');
    }

    public static function jobRunning(): self
    {
        return new self(409, 'JOB_RUNNING', 'research.errors.job_running');
    }

    public static function questionRequired(): self
    {
        return new self(422, 'QUESTION_REQUIRED', 'discover.errors.question_required');
    }

    public static function duplicate(): self
    {
        return new self(409, 'DUPLICATE_SOURCE', 'discover.errors.duplicate');
    }
}
