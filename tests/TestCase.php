<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /**
     * Refuses to run anywhere but an in-memory SQLite database, before RefreshDatabase can touch it.
     *
     * On 2026-12-16 the suite, started as a child process of an artisan command
     * (wow:weekly-spell-refresh), ran against the real local MySQL database and RefreshDatabase emptied
     * it, twice: the child picked up the parent's real DB settings, and `force="true"` in phpunit.xml did
     * not stop it. Whatever the route, this check sits at the point of danger: every test fails loudly
     * instead.
     */
    public function createApplication()
    {
        $app = parent::createApplication();

        $default = $app['config']->get('database.default');
        $database = $app['config']->get("database.connections.{$default}.database");

        if ($default !== 'sqlite' || $database !== ':memory:') {
            throw new \RuntimeException("Refusing to run tests against the '{$default}' database '{$database}': "
                .'tests only run on in-memory SQLite (phpunit.xml). Something passed real DB settings into the test process.');
        }

        return $app;
    }
}
