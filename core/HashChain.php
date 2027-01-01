<?php

namespace OpenHisab;

use OpenHisab\Support\Canonical;
use OpenHisab\Support\Clock;
use OpenHisab\Support\Db;
use OpenHisab\Support\Money;

/**
 * Tamper evidence (spec §4 rule 15, docs/01 H3).
 *
 * One chain head row per company, locked first in every write transaction, so postings form a single ordered
 * chain: row_hash = SHA-256(prev_hash || canonical JSON of header and lines). The payload is always built from
 * the stored rows, so posting and verification hash the same bytes. status and reversed_by_id are left out:
 * they are the only fields that may change after posting (spec §4 rule 3).
 */
final class HashChain
{
    public function __construct(private Db $db) {}

    /** @return object{company_id:int, last_entry_id:?int, last_hash:?string, last_audit_id:?int, last_audit_hash:?string} */
    public function lockHead(int $companyId): object
    {
        $lock = fn () => $this->db->selectOne('SELECT * FROM acc.hash_chain_head WHERE company_id = ? FOR UPDATE', [$companyId]);
        if (($head = $lock()) === null) {
            $this->db->insertMissing('hash_chain_head', ['company_id' => $companyId]);
            $head = $lock();
        }

        return $head;
    }

    /** Hash entry $entryId (already numbered and stamped) onto the chain. The head must be locked. */
    public function seal(int $companyId, int $entryId, ?string $previous): string
    {
        $hash = Canonical::hash($previous, $this->payload($entryId));
        $this->db->update('UPDATE acc.journal_entry SET row_hash = ? WHERE id = ?', [$hash, $entryId]);
        $this->db->update('UPDATE acc.hash_chain_head SET last_entry_id = ?, last_hash = ? WHERE company_id = ?', [$entryId, $hash, $companyId]);

        return $hash;
    }

    /** @return array<string, mixed> */
    public function payload(int $entryId): array
    {
        $e = $this->db->selectOne(
            'SELECT e.*, vt.code AS voucher_type FROM acc.journal_entry e
             JOIN acc.voucher_type vt ON vt.id = e.voucher_type_id WHERE e.id = ?', [$entryId]);

        $lines = $this->db->select(
            'SELECT l.line_no, a.code AS account, p.code AS party, cc.code AS cost_centre, f.code AS fund,
                    l.debit, l.credit, l.tax_code_id, l.bill_ref
             FROM acc.journal_line l
             JOIN acc.account a           ON a.id = l.account_id
             LEFT JOIN acc.party p        ON p.id = l.party_id
             LEFT JOIN acc.cost_centre cc ON cc.id = l.cost_centre_id
             LEFT JOIN acc.fund f         ON f.id = l.fund_id
             WHERE l.entry_id = ? ORDER BY l.line_no', [$entryId]);

        return [
            'company_id' => (int) $e->company_id,
            'voucher_type' => $e->voucher_type,
            'voucher_no' => $e->voucher_no,
            'voucher_date' => $e->voucher_date,
            'fiscal_period_id' => (int) $e->fiscal_period_id,
            'narration' => $e->narration,
            'reference' => $e->reference,
            'currency_code' => $e->currency_code,
            'fx_rate' => (string) Money::of($e->fx_rate)->toScale(8),
            'reversal_of_id' => $e->reversal_of_id === null ? null : (int) $e->reversal_of_id,
            'ic_link_id' => $e->ic_link_id,
            'created_by' => $e->created_by,
            'approved_by' => $e->approved_by,
            'posted_by' => $e->posted_by,
            'posted_at_utc' => Clock::iso($e->posted_at_utc),
            'lines' => array_map(fn (object $l) => [
                'line_no' => (int) $l->line_no,
                'account' => $l->account,
                'party' => $l->party,
                'cost_centre' => $l->cost_centre,
                'fund' => $l->fund,
                'debit' => Money::db(Money::of($l->debit)),
                'credit' => Money::db(Money::of($l->credit)),
                'tax_code' => $l->tax_code_id === null ? null : (string) $l->tax_code_id,
                'bill_ref' => $l->bill_ref,
            ], $lines),
        ];
    }

    /**
     * Recompute both chains of a company. Returns one row per problem; an empty list means intact.
     *
     * @return list<array<string, mixed>>
     */
    public function verify(int $companyId): array
    {
        $head = $this->db->selectOne('SELECT * FROM acc.hash_chain_head WHERE company_id = ?', [$companyId]);
        $problems = [];

        // Journal chain: follow prev_hash links from the first posted entry.
        $entries = $this->db->select(
            'SELECT id, prev_hash, row_hash FROM acc.journal_entry WHERE company_id = ? AND row_hash IS NOT NULL', [$companyId]);
        $problems = [...$problems, ...$this->walk('journal_entry', $entries, $head?->last_entry_id, $head?->last_hash,
            fn (object $row, ?string $prev) => Canonical::hash($prev, $this->payload((int) $row->id)))];

        $audit = $this->db->select('SELECT * FROM acc.audit_log WHERE company_id = ?', [$companyId]);
        $problems = [...$problems, ...$this->walk('audit_log', $audit, $head?->last_audit_id, $head?->last_audit_hash,
            fn (object $row, ?string $prev) => Canonical::hash($prev, AuditLog::payload($row)))];

        return $problems;
    }

    /**
     * @param  array<object>  $rows
     * @param  callable(object, ?string): string  $recompute
     * @return list<array<string, mixed>>
     */
    private function walk(string $table, array $rows, ?int $lastId, ?string $lastHash, callable $recompute): array
    {
        $problems = [];
        $byPrev = [];
        foreach ($rows as $row) {
            $key = $row->prev_hash ?? '';
            if (isset($byPrev[$key])) {
                $problems[] = ['chain' => $table, 'id' => (int) $row->id, 'problem' => 'fork'];
            }
            $byPrev[$key] = $row;
        }

        $prev = null;
        $seen = 0;
        $last = null;
        while (($row = $byPrev[$prev ?? ''] ?? null) !== null) {
            $hash = $recompute($row, $prev);
            if (! hash_equals($hash, (string) $row->row_hash)) {
                $problems[] = ['chain' => $table, 'id' => (int) $row->id, 'problem' => 'hash mismatch'];
            }
            $prev = $row->row_hash;
            $last = $row;
            $seen++;
        }

        if ($seen !== count($rows)) {
            $problems[] = ['chain' => $table, 'id' => null, 'problem' => 'broken: '.(count($rows) - $seen).' rows off the chain'];
        }
        if ($last !== null && ((int) $last->id !== $lastId || $last->row_hash !== $lastHash)) {
            $problems[] = ['chain' => $table, 'id' => (int) $last->id, 'problem' => 'head does not point at the last row'];
        }

        return $problems;
    }
}
