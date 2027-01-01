-- Suspense ledgers with a balance at :to. Params: company, to.
SELECT a.code, SUM(l.debit - l.credit) AS balance
FROM acc.journal_line l
JOIN acc.journal_entry e ON e.id = l.entry_id
JOIN acc.account a       ON a.id = l.account_id
WHERE e.company_id = :company AND e.status IN ('POSTED', 'REVERSED')
  AND a.sub_type = 'SUSPENSE' AND e.voucher_date <= :to
GROUP BY a.code
HAVING ROUND(SUM(l.debit - l.credit), 4) <> 0;
