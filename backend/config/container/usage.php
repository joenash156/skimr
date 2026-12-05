<?php

declare(strict_types=1);

use App\Projects\UsageController;

use function DI\autowire;

return [
    UsageController::class => autowire(),
];
