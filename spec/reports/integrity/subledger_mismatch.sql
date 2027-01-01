-- Control accounts whose balance differs from the sum of their party balances. Params: company.
SELECT a.code, SUM(l.debit - l.credit) AS balance,
       SUM(CASE WHEN l.party_id IS NOT NULL THEN l.debit - l.credit ELSE 0 END) AS party_total
FROM acc.journal_line l
JOIN acc.journal_entry e ON e.id = l.entry_id
JOIN acc.account a       ON a.id = l.account_id
WHERE e.company_id = :company AND e.status IN ('POSTED', 'REVERSED') AND a.is_control = TRUE
GROUP BY a.code
HAVING ROUND(SUM(CASE WHEN l.party_id IS NULL THEN l.debit - l.credit ELSE 0 END), 4) <> 0;
