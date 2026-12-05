<?php

declare(strict_types=1);

use App\Admin\AdminController;
use App\Security\Middleware\AuthMiddleware;
use App\Security\Middleware\RoleGuard;
use Slim\App;
use Slim\Routing\RouteCollectorProxy;

/**
 * Admin console (F12): users, usage stats, audit log. Slim runs the last
 * middleware added first, so AuthMiddleware sets the user before RoleGuard.
 *
 * @param App<\Psr\Container\ContainerInterface|null> $app
 */
return static function (App $app): void {
    $app->group('/api/v1/admin', function (RouteCollectorProxy $admin): void {
        $user = '/users/{userId:[0-9a-fA-F-]{36}}';
        $admin->get('/users', [AdminController::class, 'users']);
        $admin->get($user, [AdminController::class, 'user']);
        $admin->post($user . '/{action:[a-z-]+}', [AdminController::class, 'act']);
        $admin->get('/stats', [AdminController::class, 'stats']);
        $admin->get('/audit-logs', [AdminController::class, 'auditLogs']);
        $admin->get('/audit-logs/export', [AdminController::class, 'exportAuditLogs']);
    })->add(RoleGuard::allow('admin', 'super_admin'))->add(AuthMiddleware::class);
};
