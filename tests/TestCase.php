<?php

namespace Tests;

use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Tests\Support\DisposableDatabaseGuard;

abstract class TestCase extends BaseTestCase
{
    protected function setUpTraits()
    {
        // Laravel calls this after bootstrapping the application, but before
        // RefreshDatabase/DatabaseMigrations can execute migrate:fresh.
        $uses = class_uses_recursive(static::class);
        if (array_intersect([RefreshDatabase::class, DatabaseMigrations::class, DatabaseTruncation::class, DatabaseTransactions::class], $uses)) {
            DisposableDatabaseGuard::assertSafe($this->app);
        }

        return parent::setUpTraits();
    }
}
