<?php

declare(strict_types=1);

namespace Whity\Core\Document\Opinion;

use PDO;
use Psr\Log\LoggerInterface;
use Whity\Core\Document\Routing\RouteRecipientRepository;
use Whity\Core\Document\Routing\RouteRepository;
use Whity\Core\Document\Routing\RouteStepRepository;
use Whity\Core\Document\Routing\RouteSubjectRegistry;
use Whity\Core\Document\Routing\RouteSubjectVersionRepository;
use Whity\Core\Identity\ProfileEmailRepository;
use Whity\Core\Mail\BrandedEmailSender;
use Whity\Core\Notification\NotificationDispatcher;
use Whity\Core\Notification\NotificationPreferenceRepository;
use Whity\Core\Notification\NotificationPreferenceResolver;
use Whity\Core\Notification\NotificationRepository;
use Whity\Core\Notification\TransportRegistry;
use Whity\Core\Queue\QueueService;
use Whity\Core\Settings\SettingsService;

/** The opinions service as the queue worker builds it, for the sweep (WHIT-1712). */
final class OpinionServices
{
    public static function forWorker(
        PDO $pdo,
        SettingsService $settings,
        TransportRegistry $transports,
        QueueService $queue,
        LoggerInterface $logger,
        BrandedEmailSender $sender,
        string $appUrl,
    ): RouteOpinions {
        return new RouteOpinions(
            $pdo,
            new RouteOpinionRepository($pdo),
            new RouteRepository($pdo),
            new RouteStepRepository($pdo),
            new RouteRecipientRepository($pdo),
            // The sweep asks nothing of a subject: the notices name the route's own title.
            new RouteSubjectRegistry(),
            new RouteSubjectVersionRepository($pdo),
            new OpinionNotifier(
                new NotificationDispatcher(
                    new NotificationRepository($pdo),
                    $transports,
                    $queue,
                    null,
                    $logger,
                    new NotificationPreferenceResolver(new NotificationPreferenceRepository($pdo)),
                    null,
                    $sender->gate(),
                ),
                $settings,
                $sender,
                new ProfileEmailRepository($pdo),
                $appUrl,
                new NotificationRepository($pdo),
            ),
        );
    }
}
