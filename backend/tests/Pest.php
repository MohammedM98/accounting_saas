<?php

use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Pest\TestSuite;
use PHPUnit\Framework\AssertionFailedError;
use Tests\TestCase;

/*
| Every test runs on the Laravel test case. Feature tests talk to the MySQL test database
| `accounting_test` and to Redis (start them with `./scripts/dev-services.sh`).
|
| After every test that uses the database, books:check (rules section 5) runs and fails the test on
| any row it finds (docs/tests.md section 6). The group books-unchecked is skipped: the tests that
| break the books on purpose (BooksCheckTest) and the numbering tests of PK-03 and PK-04 that take
| numbers with no document. No other test may join that group.
*/

pest()->extend(TestCase::class)->afterEach(function () {
    // Never skip silently: a hook that cannot see its test would leave the whole suite unchecked.
    $test = TestSuite::getInstance()->test ?? throw new LogicException('The books:check hook cannot see the current test.');
    $usesDatabase = array_intersect([RefreshDatabase::class, DatabaseTruncation::class], class_uses_recursive($test)) !== [];
    if ($usesDatabase && ! in_array('books-unchecked', $test->groups(), true)) {
        assertBooksClean();
    }
})->in('Feature', 'Unit', 'Rules');

/** Fails with books:check's rows when it finds any. */
function assertBooksClean(): void
{
    if (Artisan::call('books:check') !== 0) {
        throw new AssertionFailedError("books:check found broken books:\n".Artisan::output());
    }
}
