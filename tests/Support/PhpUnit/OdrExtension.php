<?php

namespace ODR\Tests\Support\PhpUnit;

use ODR\Tests\Support\CleanupRegistry;
use ODR\Tests\Support\Guards;
use ODR\Tests\Support\RedisCleaner;
use PHPUnit\Event\TestRunner\ExecutionFinished;
use PHPUnit\Event\TestRunner\ExecutionFinishedSubscriber;
use PHPUnit\Runner\Extension\Extension;
use PHPUnit\Runner\Extension\Facade;
use PHPUnit\Runner\Extension\ParameterCollection;
use PHPUnit\TextUI\Configuration\Configuration;

/**
 * Runs the safety guards when PHPUnit starts (a failure stops the run with exit code 2), and the
 * cleanup registry plus the test-prefix Redis sweep when the run ends.
 */
final class OdrExtension implements Extension
{
    public function bootstrap(Configuration $configuration, Facade $facade, ParameterCollection $parameters): void
    {
        try {
            Guards::checkStatic();
        } catch (\Throwable $e) {
            fwrite(STDERR, "\nODR test guard failed: ".$e->getMessage()."\nNothing was run.\n");
            exit(2);
        }

        $facade->registerSubscriber(new class implements ExecutionFinishedSubscriber {
            public function notify(ExecutionFinished $event): void
            {
                // WP3's fixtures register their undo actions with the CleanupRegistry
                foreach (CleanupRegistry::runAll() as $failure)
                    fwrite(STDERR, "\nODR test cleanup problem: ".$failure."\n");

                // only if the run used Redis at all: the kernel needs the private config to exist
                try {
                    RedisCleaner::flushTestPrefix();
                } catch (\Throwable $e) {
                    fwrite(STDERR, "\nODR test Redis cleanup problem: ".$e->getMessage()."\n");
                }
            }
        });
    }
}
