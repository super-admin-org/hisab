-- Balance of one ledger before :from (spec §10.2). Income and expense accounts start from :fy_start.
-- Params: company, account, from, fy_start.
SELECT COALESCE(SUM(l.debit - l.credit), 0) AS balance
FROM acc.journal_line l
JOIN acc.journal_entry e ON e.id = l.entry_id
JOIN acc.voucher_type vt ON vt.id = e.voucher_type_id
JOIN acc.account a       ON a.id = l.account_id
WHERE e.company_id = :company
  AND a.code = :account
  AND e.status IN ('POSTED', 'REVERSED')
  AND e.voucher_date < :from
  AND (vt.nature <> 'CLOSING' OR e.voucher_date < :fy_start)
  AND (a.class IN ('ASSET', 'LIABILITY', 'EQUITY') OR e.voucher_date >= :fy_start);
