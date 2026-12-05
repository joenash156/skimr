<?php

declare(strict_types=1);

use App\Export\Http\ExportController;

use function DI\autowire;

return [
    ExportController::class => autowire(),
];
