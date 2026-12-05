<?php

declare(strict_types=1);

use App\Projects\Sharing\SharingLinks;
use Psr\Container\ContainerInterface;

/** Sharing (F18). Everything else in App\Projects\Sharing is autowired. */
return [
    SharingLinks::class => static function (ContainerInterface $c): SharingLinks {
        /** @var array{app: array{url: string}} $settings */
        $settings = $c->get('settings');

        return new SharingLinks($settings['app']['url']);
    },
];
