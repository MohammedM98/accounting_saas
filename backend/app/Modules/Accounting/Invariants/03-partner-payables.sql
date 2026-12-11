-- Invariant 3, payables (rules section 5): the mirror of the receivables query, on the payable account,
-- credit - debit. BooksCheck fills the parts placeholder with the document parts of config/invariant_parts.php.
SELECT 'payable' AS side, tenant_id, partner_id, currency_id, SUM(amt) AS difference FROM (
  SELECT jl.tenant_id, jl.partner_id, jl.currency_id, jl.credit - jl.debit AS amt
  FROM journal_lines jl
  JOIN journal_entries je ON je.tenant_id = jl.tenant_id AND je.id = jl.journal_entry_id
  JOIN partners p ON p.tenant_id = jl.tenant_id AND p.id = jl.partner_id
  WHERE je.status IN ('posted', 'reversed') AND je.source_type IS NOT NULL
    AND jl.account_id = p.payable_account_id
  {parts}
) x
GROUP BY tenant_id, partner_id, currency_id
HAVING SUM(amt) <> 0;
