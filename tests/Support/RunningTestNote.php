<?php

declare(strict_types=1);

namespace Tests\Support;

use PHPUnit\Event\Test\Finished;
use PHPUnit\Event\Test\FinishedSubscriber;
use PHPUnit\Event\Test\PreparationStarted;
use PHPUnit\Event\Test\PreparationStartedSubscriber;
use PHPUnit\Runner\Extension\Extension;
use PHPUnit\Runner\Extension\Facade;
use PHPUnit\Runner\Extension\ParameterCollection;
use PHPUnit\TextUI\Configuration\Configuration;

/**
 * Keeps one small file per worker with the test it is on (WHIT-2001).
 *
 * ParaTest prints dots, so a hung run's log never says which test it hung on.
 * scripts/ci-paratest.sh sets RUNNING_TESTS_DIR and reads these files when the
 * time is up. Without that variable this does nothing.
 */
final class RunningTestNote implements Extension
{
    public function bootstrap(Configuration $configuration, Facade $facade, ParameterCollection $parameters): void
    {
        $dir = getenv('RUNNING_TESTS_DIR');
        if (!is_string($dir) || $dir === '' || !is_dir($dir)) {
            return;
        }
        $file = $dir . '/' . getmypid();
        $note = static function (string $what) use ($file): void {
            file_put_contents($file, gmdate('H:i:s') . ' ' . $what . "\n");
        };

        $facade->registerSubscribers(
            new class ($note) implements PreparationStartedSubscriber {
                public function __construct(private readonly \Closure $note)
                {
                }

                public function notify(PreparationStarted $event): void
                {
                    ($this->note)('running ' . $event->test()->id());
                }
            },
            new class ($note) implements FinishedSubscriber {
                public function __construct(private readonly \Closure $note)
                {
                }

                public function notify(Finished $event): void
                {
                    ($this->note)('finished ' . $event->test()->id());
                }
            }
        );
    }
}
