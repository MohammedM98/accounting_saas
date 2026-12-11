-- Invariant 7, the movement (rules section 5): the lines vouchers and cheque events put on a cash account's
-- ledger account equal the movement those documents give. BooksCheck fills the parts placeholder with the document parts
-- of config/invariant_parts.php (each a "SELECT tenant_id, cash_account_id, amt" from parts/).
SELECT tenant_id, cash_account_id, SUM(amt) AS difference FROM (
  SELECT ca.tenant_id, ca.id AS cash_account_id, jl.debit - jl.credit AS amt
  FROM cash_accounts ca
  JOIN journal_lines jl ON jl.tenant_id = ca.tenant_id AND jl.account_id = ca.account_id
  JOIN journal_entries je ON je.tenant_id = jl.tenant_id AND je.id = jl.journal_entry_id
  WHERE je.status IN ('posted', 'reversed') AND je.source_type IN ('vouchers', 'cheque_events')
  {parts}
) x
GROUP BY tenant_id, cash_account_id
HAVING SUM(amt) <> 0;
