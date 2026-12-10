-- Invariant 10 (rules section 5): no booked line is on a group account, outside its period's dates,
-- or in a locked period after the lock time (the closing entry excepted, R-03).
SELECT je.tenant_id, je.id
FROM journal_entries je
JOIN journal_lines jl ON jl.tenant_id = je.tenant_id AND jl.journal_entry_id = je.id
JOIN accounts a ON a.tenant_id = jl.tenant_id AND a.id = jl.account_id
JOIN periods p ON p.tenant_id = je.tenant_id AND p.id = je.period_id
WHERE je.status IN ('posted', 'reversed')
  AND (a.is_group = 1
       OR je.entry_date NOT BETWEEN p.start_date AND p.end_date
       OR (p.status = 'locked' AND je.posted_at > p.locked_at AND je.type <> 'closing'));
