<?php

declare(strict_types=1);

namespace App\Export;

use App\Shared\Exception\HttpException;

/** The export endpoint's own error codes (docs/api/openapi.yaml, tag Export). */
final class ExportException extends HttpException
{
    public static function noSources(): self
    {
        return new self(409, 'NO_SOURCES', 'export.errors.no_sources');
    }

    public static function synthesisRequired(): self
    {
        return new self(409, 'SYNTHESIS_REQUIRED', 'export.errors.synthesis_required');
    }
}
