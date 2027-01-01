-- Voucher numbering with gaps, per voucher type and fiscal year. Numbers start at 1. Params: company.
SELECT vt.code, fp.fiscal_year_id, MIN(e.voucher_seq) AS first_seq, MAX(e.voucher_seq) AS last_seq,
       COUNT(*) AS vouchers
FROM acc.journal_entry e
JOIN acc.voucher_type vt  ON vt.id = e.voucher_type_id
JOIN acc.fiscal_period fp ON fp.id = e.fiscal_period_id
WHERE e.company_id = :company AND e.voucher_no IS NOT NULL
GROUP BY vt.code, fp.fiscal_year_id
HAVING MIN(e.voucher_seq) <> 1 OR MAX(e.voucher_seq) <> COUNT(*) OR COUNT(DISTINCT e.voucher_seq) <> COUNT(*);
