<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Tests drop tables. Refuse any database but the test one (a cached config would point elsewhere).
        if (DB::connection()->getDatabaseName() !== 'accounting_test') {
            throw new RuntimeException('Tests run only on the accounting_test database; run `php artisan config:clear`.');
        }
    }
}
