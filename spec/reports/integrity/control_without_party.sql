-- Lines on control accounts without a party, or with a party of the wrong type. Params: company.
SELECT l.entry_id, l.line_no, a.code, p.code AS party
FROM acc.journal_line l
JOIN acc.journal_entry e ON e.id = l.entry_id
JOIN acc.account a       ON a.id = l.account_id
LEFT JOIN acc.party p    ON p.id = l.party_id
WHERE e.company_id = :company AND e.status IN ('POSTED', 'REVERSED') AND a.is_control = TRUE
  AND (p.id IS NULL OR p.party_type <> a.party_type);
