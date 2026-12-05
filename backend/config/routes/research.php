<?php

declare(strict_types=1);

use App\Research\Http\ResearchController;
use App\Security\Middleware\AuthMiddleware;
use Slim\App;
use Slim\Routing\RouteCollectorProxy;

/*
 * Search, themes, methods and syntheses (spec 10.2, F08-F11). Contract:
 * docs/api/openapi.yaml, tag Research.
 */
return static function (App $app): void {
    // Not `static`: Slim binds group callbacks to the container.
    $app->group('/api/v1/projects/{projectId:[0-9a-fA-F-]{36}}', function (RouteCollectorProxy $project): void {
        $project->get('/search', [ResearchController::class, 'search']);
        $project->get('/themes', [ResearchController::class, 'themes']);
        $project->post('/themes', [ResearchController::class, 'runThemes']);
        $project->patch('/themes/{themeId:[0-9a-fA-F-]{36}}', [ResearchController::class, 'updateTheme']);
        $project->get('/methods', [ResearchController::class, 'methods']);
        $project->get('/syntheses', [ResearchController::class, 'syntheses']);
        $project->post('/syntheses', [ResearchController::class, 'generateSynthesis']);
        $project->get('/syntheses/{synthesisId:[0-9a-fA-F-]{36}}', [ResearchController::class, 'synthesis']);
        $project->patch('/syntheses/{synthesisId:[0-9a-fA-F-]{36}}', [ResearchController::class, 'updateSynthesis']);
    })->add(AuthMiddleware::class);
};
