-- Vouchers whose debits and credits differ. Params: company.
SELECT l.entry_id, SUM(l.debit) AS debit, SUM(l.credit) AS credit
FROM acc.journal_line l
JOIN acc.journal_entry e ON e.id = l.entry_id
WHERE e.company_id = :company AND e.status IN ('POSTED', 'REVERSED')
GROUP BY l.entry_id
HAVING ROUND(SUM(l.debit) - SUM(l.credit), 4) <> 0;
