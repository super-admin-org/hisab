-- Balance of every fund at :to (docs/04 P2): its balance ledger plus the income less the expenditure tagged with
-- it. Credit-positive: a fund with money in it shows a positive balance. Params: company, to.
SELECT f.code, f.name, f.restriction,
  COALESCE(SUM(l.credit - l.debit), 0) AS balance
FROM acc.fund f
LEFT JOIN acc.journal_line l ON l.fund_id = f.id
  AND EXISTS (SELECT 1 FROM acc.journal_entry x WHERE x.id = l.entry_id AND x.status IN ('POSTED', 'REVERSED') AND x.voucher_date <= :to)
  AND EXISTS (SELECT 1 FROM acc.account a WHERE a.id = l.account_id AND a.class IN ('EQUITY', 'INCOME', 'EXPENSE'))
WHERE f.company_id = :company
GROUP BY f.code, f.name, f.restriction
ORDER BY f.code;
