<?php

declare(strict_types=1);

use App\Projects\ProjectController;

use function DI\autowire;

return [
    ProjectController::class => autowire(),
];
