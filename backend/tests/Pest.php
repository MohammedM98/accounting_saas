<?php

use Tests\TestCase;

/*
| Every test runs on the Laravel test case. Feature tests talk to the MySQL
| test database `accounting_test` and to Redis (start them with
| `./scripts/dev-services.sh`).
*/

pest()->extend(TestCase::class)->in('Feature', 'Unit', 'Rules');
