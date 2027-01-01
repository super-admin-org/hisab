-- Movements of every ledger and fund in a range (docs/08 §4, income and expenditure by fund). Posted and reversed
-- vouchers count, so a reversal pair nets to zero. Closing vouchers are left out. Params: company, from, to.
SELECT a.code, a.name, a.class, a.sub_type, a.fs_line_code, f.code AS fund,
       SUM(l.debit) AS debit, SUM(l.credit) AS credit
FROM acc.journal_line l
JOIN acc.journal_entry e ON e.id = l.entry_id
JOIN acc.voucher_type vt ON vt.id = e.voucher_type_id
JOIN acc.account a       ON a.id = l.account_id
LEFT JOIN acc.fund f     ON f.id = l.fund_id
WHERE e.company_id = :company
  AND e.status IN ('POSTED', 'REVERSED')
  AND e.voucher_date BETWEEN :from AND :to
  AND vt.nature <> 'CLOSING'
GROUP BY a.code, a.name, a.class, a.sub_type, a.fs_line_code, f.code
ORDER BY a.code, f.code;
