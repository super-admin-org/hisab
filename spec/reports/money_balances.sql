-- Opening and closing balance of every cash and bank ledger (docs/08 §2 step 5). The opening is everything before
-- :from plus the OPENING voucher, as in the trial balance. Params: company, from, to.
SELECT a.code, a.name, a.sub_type,
  COALESCE(SUM(CASE WHEN e.voucher_date < :from OR vt.nature = 'OPENING' THEN l.debit - l.credit END), 0) AS opening,
  COALESCE(SUM(l.debit - l.credit), 0)                                                                   AS closing
FROM acc.account a
LEFT JOIN acc.journal_line l ON l.account_id = a.id
  AND EXISTS (SELECT 1 FROM acc.journal_entry x WHERE x.id = l.entry_id AND x.status IN ('POSTED', 'REVERSED') AND x.voucher_date <= :to)
LEFT JOIN acc.journal_entry e ON e.id = l.entry_id
LEFT JOIN acc.voucher_type vt ON vt.id = e.voucher_type_id
WHERE a.company_id = :company AND a.sub_type IN ('CASH', 'BANK') AND a.is_group = FALSE
GROUP BY a.code, a.name, a.sub_type
ORDER BY a.code;
