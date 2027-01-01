-- Lines on accounts with cost_centre_rule REQUIRED that carry no cost centre. Params: company.
SELECT l.entry_id, l.line_no, a.code
FROM acc.journal_line l
JOIN acc.journal_entry e ON e.id = l.entry_id
JOIN acc.account a       ON a.id = l.account_id
WHERE e.company_id = :company AND e.status IN ('POSTED', 'REVERSED')
  AND a.cost_centre_rule = 'REQUIRED' AND l.cost_centre_id IS NULL;
