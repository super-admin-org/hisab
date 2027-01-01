-- Lines of one ledger from :from to :to (spec §10.2). The port adds the running balance to the opening.
-- Params: company, account, from, to, include_closing (0/1).
SELECT e.id AS entry_id, e.voucher_date, e.voucher_no, e.narration, e.reference,
       l.line_no, l.debit, l.credit, l.line_narration, l.bill_ref, l.instrument_type, l.instrument_no,
       p.code AS party, cc.code AS cost_centre
FROM acc.journal_line l
JOIN acc.journal_entry e     ON e.id = l.entry_id
JOIN acc.voucher_type vt     ON vt.id = e.voucher_type_id
JOIN acc.account a           ON a.id = l.account_id
LEFT JOIN acc.party p        ON p.id = l.party_id
LEFT JOIN acc.cost_centre cc ON cc.id = l.cost_centre_id
WHERE e.company_id = :company
  AND a.code = :account
  AND e.status IN ('POSTED', 'REVERSED')
  AND e.voucher_date BETWEEN :from AND :to
  AND (vt.nature <> 'CLOSING' OR :include_closing = 1)
ORDER BY e.voucher_date, e.voucher_no, l.line_no;
