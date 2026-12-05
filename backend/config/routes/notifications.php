<?php

declare(strict_types=1);

use App\Notifications\NotificationController;
use App\Security\Middleware\AuthMiddleware;
use Slim\App;
use Slim\Routing\RouteCollectorProxy;

/**
 * Notifications (R5): the in-app list and the bell.
 *
 * @param App<\Psr\Container\ContainerInterface|null> $app
 */
return static function (App $app): void {
    $app->group('/api/v1', function (RouteCollectorProxy $api): void {
        $api->get('/notifications', [NotificationController::class, 'index']);
        $api->patch('/notifications', [NotificationController::class, 'markRead']);
    })->add(AuthMiddleware::class);
};
