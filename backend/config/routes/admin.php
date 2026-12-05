<?php

declare(strict_types=1);

use App\Admin\AdminController;
use App\Admin\SuperAdminController;
use App\Security\Middleware\AuthMiddleware;
use App\Security\Middleware\RoleGuard;
use Slim\App;
use Slim\Routing\RouteCollectorProxy;

/**
 * Admin console (F12): users, usage stats, audit log (admins and super
 * admins); admins and settings (super admins only). Slim runs the last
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

    $app->group('/api/v1/admin', function (RouteCollectorProxy $super): void {
        $super->get('/admins', [SuperAdminController::class, 'admins']);
        $super->post('/admins', [SuperAdminController::class, 'invite']);
        $super->post('/admins/{userId:[0-9a-fA-F-]{36}}/{action:[a-z-]+}', [SuperAdminController::class, 'act']);
        $super->get('/settings', [SuperAdminController::class, 'settings']);
        $super->patch('/settings', [SuperAdminController::class, 'updateSettings']);
    })->add(RoleGuard::allow('super_admin'))->add(AuthMiddleware::class);
};
