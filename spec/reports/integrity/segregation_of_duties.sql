-- Vouchers approved by their creator on types that require approval. Params: company.
SELECT e.id, e.voucher_no, e.created_by, e.approved_by
FROM acc.journal_entry e
JOIN acc.voucher_type vt ON vt.id = e.voucher_type_id
WHERE e.company_id = :company AND e.status IN ('POSTED', 'REVERSED')
  AND vt.requires_approval = TRUE AND e.approved_by = e.created_by;
