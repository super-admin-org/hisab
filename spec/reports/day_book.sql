-- Day book, detailed layout (spec §10.1): every line of every voucher in date and number order.
-- Params: company, from, to, include_closing (0/1), exclude_pairs (0/1).
SELECT e.id AS entry_id, e.voucher_date, e.voucher_no, vt.code AS voucher_type, e.narration, e.status,
       l.line_no, a.code AS account, a.name AS account_name, p.code AS party, cc.code AS cost_centre,
       l.debit, l.credit, l.instrument_type, l.instrument_no
FROM acc.journal_line l
JOIN acc.journal_entry e     ON e.id = l.entry_id
JOIN acc.voucher_type vt     ON vt.id = e.voucher_type_id
JOIN acc.account a           ON a.id = l.account_id
LEFT JOIN acc.party p        ON p.id = l.party_id
LEFT JOIN acc.cost_centre cc ON cc.id = l.cost_centre_id
WHERE e.company_id = :company
  AND e.status IN ('POSTED', 'REVERSED')
  AND e.voucher_date BETWEEN :from AND :to
  AND (vt.nature <> 'CLOSING' OR :include_closing = 1)
  AND NOT (:exclude_pairs = 1 AND EXISTS (
        SELECT 1 FROM acc.journal_entry p2
        WHERE p2.status IN ('POSTED', 'REVERSED')
          AND (p2.id = e.reversed_by_id OR p2.id = e.reversal_of_id)
          AND p2.voucher_date BETWEEN :from AND :to))
ORDER BY e.voucher_date, e.voucher_no, l.line_no;
