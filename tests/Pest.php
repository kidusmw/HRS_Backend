<?php

pest()->extend(Tests\TestCase::class)
    ->use(Illuminate\Foundation\Testing\RefreshDatabase::class)
    ->in('Feature', 'Regression');

// Independent processes need committed fixtures, not RefreshDatabase transactions.
pest()->extend(Tests\TestCase::class)->in('Concurrency');
