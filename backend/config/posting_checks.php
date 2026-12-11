<?php

/*
| Line checks a later package adds to posting only (docs/packages/PK-05.md section 1, owner point 8).
| Each is a class LineRules resolves from the container and calls at posting, never on a draft save,
| once nothing else was refused: __invoke(array $head, array $lines, JournalEntryType $type):
| array<string, string>, the refused fields ('lines.n.field') with their error codes, [] when the
| entry passes. None is listed: decision 131 puts PK-06's two checks elsewhere, V-15's partner in
| LineRules itself (every save and post) and V-29's cash box in PostingService (reversals too).
*/

return [];
