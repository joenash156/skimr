<?php

declare(strict_types=1);

namespace App\Admin;

use App\Shared\Exception\HttpException;

/** The admin console's own error codes (docs/api/openapi.yaml, tag Admin). */
final class AdminException extends HttpException
{
    /** The action doesn't fit the account's status, e.g. reactivating an active user. */
    public static function invalidState(string $status): self
    {
        return new self(409, 'INVALID_STATE', 'admin.errors.invalid_state', ['status' => $status]);
    }
}
