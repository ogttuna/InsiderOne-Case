<?php

namespace Tests;

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    /**
     * Refuses to run a test unless the default connection is attached to a dedicated test database.
     *
     * This runs right after the application is created and before traits such as RefreshDatabase touch the
     * database, so it also catches configurations that bypass phpunit.xml (for example a cached config).
     */
    public function createApplication(): Application
    {
        $app = parent::createApplication();

        $database = (string) $app->make('db')->connection()->scalar('select current_database()');

        if (! str_ends_with($database, '_test')) {
            throw new RuntimeException(
                "Refusing to run tests against database [{$database}]; only databases ending in \"_test\" are allowed."
            );
        }

        return $app;
    }
}
