-- Invariant 1 (rules section 5): every booked entry balances in base currency, has at least two
-- lines, and its totals equal its lines.
SELECT je.tenant_id, je.id
FROM journal_entries je
LEFT JOIN journal_lines jl ON jl.tenant_id = je.tenant_id AND jl.journal_entry_id = je.id
WHERE je.status IN ('posted', 'reversed')
GROUP BY je.tenant_id, je.id, je.total_debit, je.total_credit
HAVING COUNT(jl.id) < 2
    OR COALESCE(SUM(jl.base_debit), 0) <> COALESCE(SUM(jl.base_credit), 0)
    OR COALESCE(SUM(jl.base_debit), 0) <> je.total_debit
    OR COALESCE(SUM(jl.base_credit), 0) <> je.total_credit;
