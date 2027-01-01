-- Transfers between money accounts in the range (docs/08 §2 step 1), shown as a memo beside receipts and payments.
-- money_in is what came into the ledger, money_out what left it. Params: company, from, to.
SELECT a.code, a.name, SUM(l.debit) AS money_in, SUM(l.credit) AS money_out
FROM acc.journal_line l
JOIN acc.journal_entry e ON e.id = l.entry_id
JOIN acc.voucher_type vt ON vt.id = e.voucher_type_id
JOIN acc.account a       ON a.id = l.account_id
WHERE e.company_id = :company
  AND e.status IN ('POSTED', 'REVERSED')
  AND e.voucher_date BETWEEN :from AND :to
  AND vt.nature = 'CONTRA'
  AND a.sub_type IN ('CASH', 'BANK')
GROUP BY a.code, a.name
ORDER BY a.code;
