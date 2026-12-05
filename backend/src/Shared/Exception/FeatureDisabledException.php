<?php

declare(strict_types=1);

namespace App\Shared\Exception;

/** The super admin turned this feature off (Settings, spec 5.4). */
final class FeatureDisabledException extends HttpException
{
    public function __construct(string $flag)
    {
        parent::__construct(403, 'FEATURE_DISABLED', 'admin.errors.feature_disabled', ['feature' => $flag]);
    }
}
