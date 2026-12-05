<?php

declare(strict_types=1);

use App\Export\Http\ExportController;
use App\Security\Middleware\AuthMiddleware;
use Slim\App;
use Slim\Routing\RouteCollectorProxy;

/**
 * Export (F17): Word, BibTeX and RIS downloads.
 *
 * @param App<\Psr\Container\ContainerInterface|null> $app
 */
return static function (App $app): void {
    // Not `static`: Slim binds group callbacks to the container.
    $app->group('/api/v1/projects/{projectId:[0-9a-fA-F-]{36}}', function (RouteCollectorProxy $project): void {
        $project->get('/export', [ExportController::class, 'download']);
    })->add(AuthMiddleware::class);
};
