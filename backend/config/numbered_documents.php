<?php

/*
| The tables whose `number` column takes a document_sequences number (R-07). books:check query 9
| (rules section 5) counts the numbers of these tables only, so a table is listed once it exists:
| journal_entries in PK-05; PK-07 adds invoices, PK-08 vouchers.
*/

return ['journal_entries'];
