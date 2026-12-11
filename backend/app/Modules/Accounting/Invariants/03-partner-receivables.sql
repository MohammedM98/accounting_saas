-- Invariant 3, receivables (rules section 5): each partner's balance on its receivable account equals
-- what its documents say it owes, per currency. The journal part counts the lines of entries with a source
-- only (manual and opening lines are left out). BooksCheck fills the parts placeholder with the document parts of
-- config/invariant_parts.php (each a "SELECT tenant_id, partner_id, currency_id, amt" from parts/).
SELECT 'receivable' AS side, tenant_id, partner_id, currency_id, SUM(amt) AS difference FROM (
  SELECT jl.tenant_id, jl.partner_id, jl.currency_id, jl.debit - jl.credit AS amt
  FROM journal_lines jl
  JOIN journal_entries je ON je.tenant_id = jl.tenant_id AND je.id = jl.journal_entry_id
  JOIN partners p ON p.tenant_id = jl.tenant_id AND p.id = jl.partner_id
  WHERE je.status IN ('posted', 'reversed') AND je.source_type IS NOT NULL
    AND jl.account_id = p.receivable_account_id
  {parts}
) x
GROUP BY tenant_id, partner_id, currency_id
HAVING SUM(amt) <> 0;
