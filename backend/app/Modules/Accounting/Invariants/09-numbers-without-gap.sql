-- Invariant 9 (rules section 5): numbers of each document type and fiscal year run 1 … n with no gap.
-- {numbered} is the UNION ALL of "SELECT tenant_id, number FROM <table> WHERE number IS NOT NULL" over
-- the tables of config/numbered_documents.php (BooksCheck builds it).
SELECT ds.tenant_id, ds.document_type, ds.series
FROM document_sequences ds
LEFT JOIN (
  {numbered}
) n ON n.tenant_id = ds.tenant_id AND n.number LIKE CONCAT(ds.prefix, '-', ds.series, '-%')
GROUP BY ds.tenant_id, ds.document_type, ds.series, ds.next_number
HAVING COUNT(n.number) <> ds.next_number - 1
    OR COALESCE(MAX(CAST(SUBSTRING_INDEX(n.number, '-', -1) AS UNSIGNED)), 0) <> ds.next_number - 1;
