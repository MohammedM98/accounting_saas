-- Invariant 3, the purchase invoices' part of 03-partner-payables.sql: every booked one takes its total from the
-- partner's balance on its payable account (decision 146 (8)). Its returns are added with PK-07-P3-06.
SELECT tenant_id, partner_id, currency_id, -total AS amt FROM invoices WHERE type = 'purchase' AND status <> 'draft';
