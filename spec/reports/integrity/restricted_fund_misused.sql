-- docs/04 §2: a restricted or endowment fund on an income or expense ledger outside its allowed ledgers, when the
-- fund has allowed ledgers. Params: company.
SELECT l.entry_id, l.line_no, a.code, f.code AS fund
FROM acc.journal_line l
JOIN acc.journal_entry e ON e.id = l.entry_id
JOIN acc.account a       ON a.id = l.account_id
JOIN acc.fund f          ON f.id = l.fund_id
WHERE e.company_id = :company AND e.status IN ('POSTED', 'REVERSED')
  AND f.restriction <> 'UNRESTRICTED' AND a.class IN ('INCOME', 'EXPENSE')
  AND EXISTS (SELECT 1 FROM acc.fund_account_rule r WHERE r.fund_id = f.id)
  AND NOT EXISTS (SELECT 1 FROM acc.fund_account_rule r WHERE r.fund_id = f.id AND r.account_id = a.id);
