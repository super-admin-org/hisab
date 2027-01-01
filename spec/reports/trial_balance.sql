-- Trial balance (spec §10.3) with the docs/01 H2 fix to the closing-voucher filter.
-- Params: company, from, to, fy_start, include_closing (0/1), exclude_pairs (0/1).
-- Amounts are signed, debit positive. The opening column holds everything dated before :from plus the
-- OPENING voucher; income and expense accounts start from :fy_start.
SELECT a.code, a.name, a.class,
  SUM(CASE WHEN e.voucher_date < :from OR vt.nature = 'OPENING' THEN l.debit - l.credit ELSE 0 END) AS opening,
  SUM(CASE WHEN e.voucher_date >= :from AND vt.nature <> 'OPENING' THEN l.debit  ELSE 0 END)     AS period_dr,
  SUM(CASE WHEN e.voucher_date >= :from AND vt.nature <> 'OPENING' THEN l.credit ELSE 0 END)     AS period_cr,
  SUM(l.debit - l.credit)                                                                         AS closing
FROM acc.journal_line l
JOIN acc.journal_entry e ON e.id = l.entry_id
JOIN acc.voucher_type vt ON vt.id = e.voucher_type_id
JOIN acc.account a       ON a.id = l.account_id
WHERE e.company_id = :company
  AND e.status IN ('POSTED', 'REVERSED')
  AND e.voucher_date <= :to
  AND (vt.nature <> 'CLOSING' OR e.voucher_date < :fy_start OR :include_closing = 1)
  AND (a.class IN ('ASSET', 'LIABILITY', 'EQUITY') OR e.voucher_date >= :fy_start)
  AND NOT (:exclude_pairs = 1 AND EXISTS (
        SELECT 1 FROM acc.journal_entry p
        WHERE p.status IN ('POSTED', 'REVERSED')
          AND (p.id = e.reversed_by_id OR p.id = e.reversal_of_id)
          AND p.voucher_date BETWEEN :from AND :to
          AND e.voucher_date >= :from))
GROUP BY a.code, a.name, a.class
ORDER BY a.code;
