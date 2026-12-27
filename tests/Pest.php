<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature', 'Regression');

// Independent processes need committed fixtures, not RefreshDatabase transactions.
pest()->extend(TestCase::class)->in('Concurrency');
