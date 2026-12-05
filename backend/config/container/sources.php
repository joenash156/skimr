<?php

declare(strict_types=1);

use App\Sources\Http\SourceController;
use App\Sources\SourceService;

use function DI\autowire;

return [
    SourceController::class => autowire(),
    SourceService::class => autowire(),
];
