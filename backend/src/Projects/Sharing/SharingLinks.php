<?php

declare(strict_types=1);

namespace App\Projects\Sharing;

/**
 * Links that leave the dashboard: the one in a project invitation (it opens
 * the accept screen, which reads ?token= and calls POST /invites/accept), and
 * a published synthesis's public page (F19).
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

    /** The public page of a published synthesis, in its own language. */
    public function publicSynthesis(string $language, string $slug): string
    {
        return rtrim($this->appUrl, '/') . '/' . $language . '/s/' . rawurlencode($slug);
    }
}
