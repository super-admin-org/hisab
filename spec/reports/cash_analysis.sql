-- Cash analysis by counter-account (docs/08 §2, P8): the base of receipts and payments and the monthly statement.
-- Vouchers with a line on a CASH or BANK ledger, except opening, closing and contra vouchers. For each other line
-- the cash effect is credit minus debit: positive is a receipt, negative a payment.
-- Params: company, from, to.
WITH cash_entries AS (
  SELECT DISTINCT l.entry_id
  FROM acc.journal_line l
  JOIN acc.journal_entry e ON e.id = l.entry_id
  JOIN acc.account a       ON a.id = l.account_id
  WHERE e.company_id = :company AND a.sub_type IN ('CASH', 'BANK')
)
SELECT a.code, a.name, f.code AS fund, SUM(l.credit - l.debit) AS cash_effect
FROM acc.journal_line l
JOIN acc.journal_entry e ON e.id = l.entry_id
JOIN acc.voucher_type vt ON vt.id = e.voucher_type_id
JOIN acc.account a       ON a.id = l.account_id
LEFT JOIN acc.fund f     ON f.id = l.fund_id
WHERE e.company_id = :company
  AND e.status IN ('POSTED', 'REVERSED')
  AND e.voucher_date BETWEEN :from AND :to
  AND vt.nature NOT IN ('OPENING', 'CLOSING', 'CONTRA')
  AND l.entry_id IN (SELECT entry_id FROM cash_entries)
  AND a.sub_type NOT IN ('CASH', 'BANK')
GROUP BY a.code, a.name, f.code
ORDER BY a.code, f.code;
