<?php

declare(strict_types=1);

use App\Users\UserPresenter;
use Psr\Container\ContainerInterface;

return [
    // Only the cloud name (no credentials) from CLOUDINARY_URL, for public avatar URLs.
    UserPresenter::class => static function (ContainerInterface $c): UserPresenter {
        /** @var array{cloudinary?: array{url?: ?string}} $settings */
        $settings = $c->get('settings');
        $url = $settings['cloudinary']['url'] ?? null;
        $host = is_string($url) && $url !== '' ? parse_url($url, PHP_URL_HOST) : null;

        return new UserPresenter(is_string($host) && $host !== '' ? $host : null);
    },
];
