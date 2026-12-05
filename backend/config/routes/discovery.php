<?php

declare(strict_types=1);

use App\Discovery\Http\DiscoveryController;
use App\Security\Middleware\AuthMiddleware;
use Slim\App;
use Slim\Routing\RouteCollectorProxy;

/**
 * Find sources, suggested searches, citation chasing and the citation map (F13, F16, F21).
 *
 * @param App<\Psr\Container\ContainerInterface|null> $app
 */
return static function (App $app): void {
    // Not `static`: Slim binds group callbacks to the container.
    $app->group('/api/v1', function (RouteCollectorProxy $api): void {
        $api->get('/discover', [DiscoveryController::class, 'search']);
        $api->group('/projects/{projectId:[0-9a-fA-F-]{36}}', function (RouteCollectorProxy $project): void {
            $project->post('/discover/add', [DiscoveryController::class, 'add']);
            $project->get('/suggestions/queries', [DiscoveryController::class, 'suggestions']);
            $project->post('/suggestions/queries', [DiscoveryController::class, 'suggest']);
            $project->get('/sources/{sourceId:[0-9a-fA-F-]{36}}/references', [DiscoveryController::class, 'references']);
            $project->get('/sources/{sourceId:[0-9a-fA-F-]{36}}/cited-by', [DiscoveryController::class, 'citedBy']);
            $project->get('/citations', [DiscoveryController::class, 'citations']);
        });
    })->add(AuthMiddleware::class);
};
