<?php

declare(strict_types=1);

use App\Demo\Console\ExportDemoCommand;
use App\Demo\Console\SeedDemoCommand;

use function DI\add;

return [
    'console.commands' => add([SeedDemoCommand::class, ExportDemoCommand::class]),
];
