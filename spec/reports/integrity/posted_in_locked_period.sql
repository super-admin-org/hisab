-- Vouchers posted after their period was locked, with no OVERRIDE entry in the audit log. Params: company.
SELECT e.id, e.voucher_no, e.posted_at_utc, fp.locked_at_utc
FROM acc.journal_entry e
JOIN acc.fiscal_period fp ON fp.id = e.fiscal_period_id
WHERE e.company_id = :company AND e.status IN ('POSTED', 'REVERSED')
  AND fp.locked_at_utc IS NOT NULL AND e.posted_at_utc > fp.locked_at_utc
  AND NOT EXISTS (SELECT 1 FROM acc.audit_log al
                  WHERE al.company_id = e.company_id AND al.entity = 'journal_entry'
                    AND al.entity_id = e.id::text AND al.action = 'OVERRIDE');
