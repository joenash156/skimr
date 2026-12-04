<?php

declare(strict_types=1);

namespace App\Sources;

use App\Shared\Exception\HttpException;

final class DuplicateSourceException extends HttpException
{
    public function __construct()
    {
        parent::__construct(409, 'DUPLICATE_SOURCE', 'sources.duplicate');
    }
}
