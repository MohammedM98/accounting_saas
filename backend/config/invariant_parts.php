<?php

/*
| The document parts of books:check's invariants 3 and 7 (rules section 5), by query file of
| app/Modules/Accounting/Invariants: each a file of Invariants/parts, one "SELECT …" that BooksCheck
| joins to the query's journal part with UNION ALL, in place of {parts}. A part is listed once its table
| exists: PK-07 adds the invoice parts of invariant 3; PK-08 the voucher and cheque parts of invariant 3
| and the voucher and cheque-event part of invariant 7. Until then each query runs on its journal part.
*/

return [
    '03-partner-receivables' => [],
    '03-partner-payables' => [],
    '07-cash-accounts' => [],
];
