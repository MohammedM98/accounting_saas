-- Invariant 7, the days (rules section 5): no cash box (active or not) ends a day below zero on its ledger
-- account, in its own currency. A day is the one CashBoxNotNegative::lowestDay reads (decision 144): the
-- booked lines grouped by entry_date, the running sum of debit - credit at the end of each.
SELECT DISTINCT tenant_id, id AS cash_account_id FROM (
  SELECT ca.tenant_id, ca.id,
         SUM(SUM(jl.debit - jl.credit)) OVER (PARTITION BY ca.tenant_id, ca.id ORDER BY je.entry_date) AS running
  FROM cash_accounts ca
  JOIN journal_lines jl ON jl.tenant_id = ca.tenant_id AND jl.account_id = ca.account_id
  JOIN journal_entries je ON je.tenant_id = jl.tenant_id AND je.id = jl.journal_entry_id
  WHERE ca.type = 'cash' AND je.status IN ('posted', 'reversed')
  GROUP BY ca.tenant_id, ca.id, je.entry_date
) r
WHERE running < 0;
