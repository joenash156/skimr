<?php

declare(strict_types=1);

namespace App\Users;

/**
 * Turns a User into the contract's `User` JSON (docs/api/openapi.yaml).
 * This is the only way a user goes into a response: it never exposes
 * password or token hashes, numeric ids or Google ids.
 */
final class UserPresenter
{
    /** @param ?string $cloudName Cloudinary's cloud name, for public avatar URLs; null hides avatars. */
    public function __construct(private readonly ?string $cloudName = null)
    {
    }

    /** @return array<string, mixed> */
    public function present(User $user): array
    {
        return [
            'id' => $user->uuid,
            'role' => $user->role,
            'status' => $user->status,
            'first_name' => $user->firstName,
            'last_name' => $user->lastName,
            'other_names' => $user->otherNames,
            'email' => $user->email,
            'email_verified' => $user->emailVerifiedAt !== null,
            'phone' => $user->phone,
            'alt_phone' => $user->altPhone,
            'institution' => $user->institution,
            'discipline' => $user->discipline,
            'avatar_url' => $this->avatarUrl($user),
            'has_password' => $user->passwordHash !== null,
            'google_linked' => $user->googleSub !== null,
            'locale' => $user->locale,
            'theme' => $user->theme,
            'citation_style' => $user->citationStyle,
            'created_at' => $user->createdAt->format(DATE_ATOM),
        ];
    }

    /**
     * Avatars are public Cloudinary images (preset `avatars`, 256 × 256 on the
     * face). The version is the profile's last change, so a new photo shows at once.
     */
    private function avatarUrl(User $user): ?string
    {
        if ($this->cloudName === null || $this->cloudName === '' || $user->avatarPublicId === null) {
            return null;
        }

        return 'https://res.cloudinary.com/' . rawurlencode($this->cloudName) . '/image/upload/v'
            . $user->updatedAt->getTimestamp() . '/' . $user->avatarPublicId;
    }
}
