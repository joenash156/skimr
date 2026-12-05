<?php

declare(strict_types=1);

use App\Discovery\DiscoveryService;
use App\Discovery\Http\DiscoveryController;
use App\Discovery\PaperDatabase;
use App\Discovery\ScholarlyClient;
use GuzzleHttp\Client;
use Psr\Container\ContainerInterface;

use function DI\autowire;

return [
    DiscoveryService::class => autowire(),
    DiscoveryController::class => autowire(),
    PaperDatabase::class => static function (ContainerInterface $container): ScholarlyClient {
        /** @var array{scholarly?: array{openalex_api_key?: ?string, semantic_scholar_api_key?: ?string}} $settings */
        $settings = $container->get('settings');

        return new ScholarlyClient(
            new Client([
                'connect_timeout' => 5,
                'timeout' => 12,
                'headers' => ['User-Agent' => 'Skimr/1.0 (research assistant)'],
            ]),
            $settings['scholarly']['openalex_api_key'] ?? null,
            $settings['scholarly']['semantic_scholar_api_key'] ?? null,
        );
    },
];
