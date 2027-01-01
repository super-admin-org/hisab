-- docs/04 §2: lines on fund_rule REQUIRED ledgers without a fund, in companies with fund accounting. Params: company.
SELECT l.entry_id, l.line_no, a.code
FROM acc.journal_line l
JOIN acc.journal_entry e ON e.id = l.entry_id
JOIN acc.account a       ON a.id = l.account_id
JOIN acc.company c       ON c.id = e.company_id
WHERE e.company_id = :company AND e.status IN ('POSTED', 'REVERSED')
  AND c.fund_accounting = TRUE AND a.fund_rule = 'REQUIRED' AND l.fund_id IS NULL;
