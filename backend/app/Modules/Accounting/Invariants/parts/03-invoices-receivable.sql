-- Invariant 3, the sales invoices' part of 03-partner-receivables.sql: every booked one takes its total from the
-- partner's balance on its receivable account, and every booked return gives its total back (decision 146 (8)).
SELECT tenant_id, partner_id, currency_id, IF(type = 'sales', -total, total) AS amt FROM invoices WHERE type IN ('sales', 'sales_return') AND status <> 'draft';
