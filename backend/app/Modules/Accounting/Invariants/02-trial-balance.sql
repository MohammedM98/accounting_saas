-- Invariant 2 (rules section 5): the trial balance balances, for the company and for each fiscal year.
SELECT je.tenant_id, je.fiscal_year_id
FROM journal_lines jl
JOIN journal_entries je ON je.tenant_id = jl.tenant_id AND je.id = jl.journal_entry_id
WHERE je.status IN ('posted', 'reversed')
GROUP BY je.tenant_id, je.fiscal_year_id WITH ROLLUP
HAVING SUM(jl.base_debit) <> SUM(jl.base_credit);
