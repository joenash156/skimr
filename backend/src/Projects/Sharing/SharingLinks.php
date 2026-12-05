<?php

declare(strict_types=1);

namespace App\Projects\Sharing;

/**
 * The link in a project invitation. It opens the dashboard's accept screen,
 * which reads ?token= and calls POST /invites/accept (signed in).
 */
final class SharingLinks
{
    public function __construct(private readonly string $appUrl)
    {
    }

    public function acceptInvite(string $token): string
    {
        return rtrim($this->appUrl, '/') . '/app/invitations/accept?token=' . rawurlencode($token);
    }
}
