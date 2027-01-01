-- docs/04 §2: the sum of all fund balances must equal assets minus liabilities, in companies with fund
-- accounting. Returns one row when they differ. Params: company.
SELECT net_assets, fund_total
FROM (
  SELECT
    SUM(CASE WHEN a.class IN ('ASSET', 'LIABILITY') THEN l.debit - l.credit ELSE 0 END) AS net_assets,
    SUM(CASE WHEN a.class IN ('EQUITY', 'INCOME', 'EXPENSE') AND l.fund_id IS NOT NULL THEN l.credit - l.debit ELSE 0 END) AS fund_total
  FROM acc.journal_line l
  JOIN acc.journal_entry e ON e.id = l.entry_id
  JOIN acc.account a       ON a.id = l.account_id
  JOIN acc.company c       ON c.id = e.company_id
  WHERE e.company_id = :company AND e.status IN ('POSTED', 'REVERSED') AND c.fund_accounting = TRUE
) t
WHERE ROUND(net_assets - fund_total, 4) <> 0;
