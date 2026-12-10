-- Invariant 9 (rules section 5): numbers of each document type and fiscal year run 1 … n with no gap.
-- A number's head (all before its last '-') is matched to prefix-series exactly. BooksCheck fills the
-- innermost subquery with the numbered tables of config/numbered_documents.php.
SELECT ds.tenant_id, ds.document_type, ds.series
FROM document_sequences ds
LEFT JOIN (
  SELECT tenant_id, LEFT(number, CHAR_LENGTH(number) - CHAR_LENGTH(SUBSTRING_INDEX(number, '-', -1)) - 1) AS head,
         COUNT(*) AS taken, MAX(CAST(SUBSTRING_INDEX(number, '-', -1) AS UNSIGNED)) AS highest
  FROM (
    {numbered}
  ) numbers
  GROUP BY tenant_id, head
) n ON n.tenant_id = ds.tenant_id AND n.head = CONCAT(ds.prefix, '-', ds.series)
WHERE COALESCE(n.taken, 0) <> ds.next_number - 1
   OR COALESCE(n.highest, 0) <> ds.next_number - 1;
