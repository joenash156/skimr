<?php

declare(strict_types=1);

namespace App\Shared\Exception;

/** Maintenance mode is on (Settings, spec 5.4); the super admin's message says when it ends. */
final class MaintenanceException extends HttpException
{
    public function __construct(?string $message)
    {
        parent::__construct(
            503,
            'MAINTENANCE',
            $message === null ? 'admin.errors.maintenance' : 'admin.errors.maintenance_message',
            $message === null ? [] : ['message' => $message],
        );
    }
}
