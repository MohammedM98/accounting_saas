<?php

/*
| The parts a later package adds to registration (database section 7): PK-02 the roles, PK-03 the
| settings, PK-04 the chart of accounts, PK-06 the tax, PK-10 the trial subscription. Each is a class
| with __invoke(Tenant $tenant, User $owner): void, which RegistrationService runs in order, inside
| the registration's transaction and as the new company, after the currencies, the default branch
| and the owner are written. A part that throws leaves no row of the company.
*/

return [
    'parts' => [],
];
