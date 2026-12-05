<?php

declare(strict_types=1);

use App\Projects\Sharing\MemberController;
use App\Projects\Sharing\PublishController;
use App\Security\Middleware\AuthMiddleware;
use Slim\App;
use Slim\Routing\RouteCollectorProxy;

/**
 * Sharing (F18): members and invitations. Publishing a synthesis (F19).
 *
 * @param App<\Psr\Container\ContainerInterface|null> $app
 */
return static function (App $app): void {
    $app->group('/api/v1', function (RouteCollectorProxy $api): void {
        $project = '/projects/{projectId:[0-9a-fA-F-]{36}}';
        $api->get($project . '/members', [MemberController::class, 'index']);
        $api->post($project . '/members', [MemberController::class, 'invite']);
        $api->delete($project . '/members/{memberId:[0-9a-fA-F-]{36}}', [MemberController::class, 'remove']);
        $api->post('/invites/accept', [MemberController::class, 'accept']);
        $publish = $project . '/syntheses/{synthesisId:[0-9a-fA-F-]{36}}/publish';
        $api->post($publish, [PublishController::class, 'publish']);
        $api->delete($publish, [PublishController::class, 'unpublish']);
    })->add(AuthMiddleware::class);
};
