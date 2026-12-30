-- Invariant 3, the purchase invoices' part of 03-partner-payables.sql: every booked one takes its total from the
-- partner's balance on its payable account, and every booked return gives its total back (decision 146 (8)).
SELECT tenant_id, partner_id, currency_id, IF(type = 'purchase', -total, total) AS amt FROM invoices WHERE type IN ('purchase', 'purchase_return') AND status <> 'draft';
