<?php

namespace Tests;

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    /**
     * Refuses to run a test unless the default connection is attached to the dedicated test database.
     *
     * This runs right after the application is created and before traits such as RefreshDatabase migrate, seed or
     * truncate anything, and before any test starts a worker. It checks where Laravel is really connected, so it also
     * catches old settings that bypass phpunit.xml (for example a cached config): the database and the role must be
     * exactly the ones phpunit.xml names, the database's name must end in "_test" and the role must not be a superuser.
     */
    public function createApplication(): Application
    {
        $app = parent::createApplication();

        /** @var object{database: string, role: string, superuser: bool} $actual */
        $actual = $app->make('db')->connection()->selectOne(
            'select current_database() as database, current_user as role, (select rolsuper from pg_roles where rolname = current_user) as superuser',
        );
        $expected = ['database' => (string) getenv('DB_DATABASE'), 'role' => (string) getenv('DB_USERNAME')];

        if ([$actual->database, $actual->role] !== array_values($expected)
            || ! str_ends_with($actual->database, '_test')
            || $actual->superuser) {
            throw new RuntimeException(sprintf(
                'Refusing to run tests: connected to database [%s] as [%s]%s, but phpunit.xml names database [%s] as [%s], a non-superuser test role.',
                $actual->database,
                $actual->role,
                $actual->superuser ? ' (a superuser)' : '',
                $expected['database'],
                $expected['role'],
            ));
        }

        return $app;
    }
}
