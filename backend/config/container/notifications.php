<?php

declare(strict_types=1);

use App\Notifications\NotificationRepository;
use App\Notifications\Notifier;
use App\Notifications\SourceBatchRepository;
use App\Projects\ProjectRepository;
use App\Shared\Clock\Clock;
use App\Shared\Mail\Mailer;
use App\Users\UserRepository;
use Doctrine\DBAL\Connection;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/** Notifications (R5). The repositories and controller are autowired. */
return [
    Notifier::class => static function (ContainerInterface $c): Notifier {
        /** @var array{app: array{url: string}} $settings */
        $settings = $c->get('settings');

        return new Notifier(
            $c->get(NotificationRepository::class),
            $c->get(SourceBatchRepository::class),
            $c->get(ProjectRepository::class),
            $c->get(UserRepository::class),
            $c->get(Mailer::class),
            $c->get(Connection::class),
            $c->get(Clock::class),
            $c->get(LoggerInterface::class),
            rtrim($settings['app']['url'], '/'),
        );
    },
];
