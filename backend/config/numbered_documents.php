<?php

/*
| The tables whose `number` column takes a document_sequences number (R-07). books:check query 9
| (rules section 5) counts the numbers of these tables only, so a table is listed once its numbers are given:
| journal_entries from PK-05, invoices from PK-07-P3-04 (decision 156); PK-08 adds vouchers.
*/

return ['journal_entries', 'invoices'];
