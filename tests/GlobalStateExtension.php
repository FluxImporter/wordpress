<?php

declare(strict_types=1);

namespace FluxImporter\Tests;

use PHPUnit\Event\Test\PreparationStarted;
use PHPUnit\Event\Test\PreparationStartedSubscriber;
use PHPUnit\Runner\Extension\Extension;
use PHPUnit\Runner\Extension\Facade;
use PHPUnit\Runner\Extension\ParameterCollection;
use PHPUnit\TextUI\Configuration\Configuration;

/**
 * Restores the WordPress stub globals before each test runs.
 *
 * PreparationStarted fires ahead of the test's own setUp(), so a class that resets the
 * globals it needs still wins; this only guarantees a clean slate underneath it.
 */
final class GlobalStateExtension implements Extension
{
    public function bootstrap(
        Configuration $configuration,
        Facade $facade,
        ParameterCollection $parameters
    ): void {
        $facade->registerSubscriber(
            new class () implements PreparationStartedSubscriber {
                public function notify(PreparationStarted $event): void
                {
                    GlobalState::restore();
                }
            },
        );
    }
}
