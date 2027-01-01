-- Lines posted to group accounts. Params: company.
SELECT l.entry_id, l.line_no, a.code
FROM acc.journal_line l
JOIN acc.journal_entry e ON e.id = l.entry_id
JOIN acc.account a       ON a.id = l.account_id
WHERE e.company_id = :company AND e.status IN ('POSTED', 'REVERSED') AND a.is_group = TRUE;
