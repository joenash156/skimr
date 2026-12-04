<?php

declare(strict_types=1);

use App\Ai\Http\AiController;
use App\Ai\Http\JobController;
use App\Security\Middleware\AuthMiddleware;
use App\Sources\Http\SourceController;
use Slim\App;
use Slim\Routing\RouteCollectorProxy;

/**
 * @param App<\Psr\Container\ContainerInterface|null> $app
 */
return static function (App $app): void {
    $app->group('/api/v1/projects/{projectId:[0-9a-fA-F-]{36}}/sources', function (RouteCollectorProxy $sources): void {
        $sources->get('', [SourceController::class, 'index']);
        $sources->post('', [SourceController::class, 'create']);
        $sources->get('/{sourceId:[0-9a-fA-F-]{36}}', [SourceController::class, 'show']);
        $sources->patch('/{sourceId:[0-9a-fA-F-]{36}}', [SourceController::class, 'update']);
        $sources->delete('/{sourceId:[0-9a-fA-F-]{36}}', [SourceController::class, 'delete']);
        $sources->get('/{sourceId:[0-9a-fA-F-]{36}}/files', [SourceController::class, 'files']);
        $sources->post('/{sourceId:[0-9a-fA-F-]{36}}/retry', [SourceController::class, 'retry']);
    })->add(AuthMiddleware::class);

    $app->group('/api/v1', function (RouteCollectorProxy $api): void {
        $api->get('/jobs/{jobId:[0-9a-fA-F-]{36}}', [JobController::class, 'show']);
        $api->get('/ai/warmup', [AiController::class, 'warmup']);
    })->add(AuthMiddleware::class);
};
