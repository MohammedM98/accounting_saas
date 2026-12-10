<?php

/*
| The checks later packages add to posting (docs/packages/PK-05.md section 1, owner point 8): PK-06
| the partner on a control account (V-15) and the cash box that may not go below zero (V-29). Each is
| a class LineRules resolves from the container and calls at posting only, never on a draft save:
| __invoke(array $head, array $lines, JournalEntryType $type): array<string, string>, the refused
| fields ('lines.n.partner_id') with their error codes, [] when the entry passes.
*/

return [];
