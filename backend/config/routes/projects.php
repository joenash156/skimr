<?php

declare(strict_types=1);

use App\Projects\ProjectController;
use App\Security\Middleware\AuthMiddleware;
use Slim\App;
use Slim\Routing\RouteCollectorProxy;

/**
 * @param App<\Psr\Container\ContainerInterface|null> $app
 */
return static function (App $app): void {
    $app->group('/api/v1/projects', function (RouteCollectorProxy $projects): void {
        $projects->get('', [ProjectController::class, 'index']);
        $projects->post('', [ProjectController::class, 'create']);
        $projects->get('/{projectId:[0-9a-fA-F-]{36}}', [ProjectController::class, 'show']);
        $projects->patch('/{projectId:[0-9a-fA-F-]{36}}', [ProjectController::class, 'update']);
        $projects->delete('/{projectId:[0-9a-fA-F-]{36}}', [ProjectController::class, 'delete']);
    })->add(AuthMiddleware::class);
};
