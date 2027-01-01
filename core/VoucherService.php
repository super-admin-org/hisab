<?php

namespace OpenHisab;

use Brick\Math\BigDecimal;
use OpenHisab\Data\PostedVoucher;
use OpenHisab\Data\VoucherDraft;
use OpenHisab\Data\VoucherLine;
use OpenHisab\Support\Db;
use OpenHisab\Support\Money;

/**
 * The voucher life cycle: DRAFT → SUBMITTED → APPROVED → POSTED (→ REVERSED), or CANCELLED before posting.
 *
 * Lines are validated when the draft is created and again at posting, because the chart or the periods may
 * change in between. Lock order in every transaction: chain head, then the entry, then the number sequence.
 */
final class VoucherService
{
    /** Rounding differences up to this go to the ROUNDING ledger (spec §4 rule 12). */
    private const ROUNDING_TOLERANCE = '1.00';

    public function __construct(
        private Db $db,
        private PeriodService $periods,
        private HashChain $chain,
        private AuditLog $audit,
    ) {}

    /**
     * $eventId marks a voucher made by the posting engine from a business event; $approver records the host's
     * approval of it.
     */
    public function createDraft(VoucherDraft $draft, string $actor, ?int $reversalOf = null, string $status = 'DRAFT', ?int $eventId = null, ?string $approver = null): int
    {
        return $this->db->transaction(function () use ($draft, $actor, $reversalOf, $status, $eventId, $approver) {
            $company = $this->db->selectOne(
                'SELECT c.id, c.base_currency, c.fund_accounting, cur.minor_units FROM acc.company c
                 JOIN acc.currency cur ON cur.code = c.base_currency WHERE c.id = ?', [$draft->companyId])
                ?? throw LedgerException::because(LedgerException::NOT_FOUND, "company {$draft->companyId}");

            $type = $this->voucherType($draft->companyId, $draft->voucherType);
            if ($approver !== null && $type->requires_approval && $approver === $actor) {
                throw LedgerException::because(LedgerException::SELF_APPROVAL, "{$actor} cannot approve their own voucher");
            }
            $period = $this->periods->resolve($draft->companyId, $type->nature, $draft->date, $draft->yearEndAdjustment);
            $this->periods->assertOpen($period, overrideSoftLock: true);   // soft locks are checked at posting

            if ($type->nature === 'OPENING') {
                $other = $this->db->selectOne(
                    "SELECT e.id FROM acc.journal_entry e JOIN acc.voucher_type vt ON vt.id = e.voucher_type_id
                     WHERE e.company_id = ? AND vt.nature = 'OPENING' AND e.status <> 'CANCELLED' LIMIT 1", [$draft->companyId]);
                if ($other !== null) {
                    throw LedgerException::because(LedgerException::OPENING_RULE, 'the company already has an opening voucher');
                }
            }

            $lines = $this->balance($draft->companyId, $this->resolveLines($draft, (bool) $company->fund_accounting, $eventId === null), (int) $company->minor_units);

            $this->chain->lockHead($draft->companyId);
            $entryId = $this->db->insertGetId('journal_entry', [
                'company_id' => $draft->companyId, 'fiscal_period_id' => $period->id, 'voucher_type_id' => $type->id,
                'voucher_date' => $draft->date, 'reference' => $draft->reference, 'narration' => $draft->narration,
                'currency_code' => $company->base_currency, 'fx_rate' => 1, 'status' => $status,
                'source_module' => $draft->sourceModule, 'source_doc_type' => $draft->sourceDocType, 'source_doc_id' => $draft->sourceDocId,
                'event_id' => $eventId, 'reversal_of_id' => $reversalOf, 'auto_reverse_on' => $draft->autoReverseOn,
                'created_by' => $actor, 'created_at_utc' => $this->db->nowUtc(),
                'approved_by' => $approver, 'approved_at_utc' => $approver === null ? null : $this->db->nowUtc(),
            ]);

            foreach ($lines as $i => $l) {
                $this->db->insert(
                    'INSERT INTO acc.journal_line (entry_id, line_no, account_id, party_id, cost_centre_id, fund_id, debit, credit,
                        tax_base, bill_ref, due_date, instrument_type, instrument_no, instrument_date, line_narration)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                    [$entryId, $i + 1, $l['account_id'], $l['party_id'], $l['cost_centre_id'], $l['fund_id'],
                        Money::db($l['debit']), Money::db($l['credit']), $l['tax_base'], $l['bill_ref'], $l['due_date'],
                        $l['instrument_type'], $l['instrument_no'], $l['instrument_date'], $l['narration']]);
            }

            $this->audit->record($draft->companyId, 'journal_entry', $entryId, 'CREATE', $actor, null, [
                'voucher_type' => $type->code, 'voucher_date' => $draft->date, 'status' => $status,
                'total' => Money::db(array_reduce($lines, fn (BigDecimal $s, array $l) => $s->plus($l['debit']), BigDecimal::zero())),
            ]);

            return $entryId;
        });
    }

    public function submit(int $entryId, string $actor): void
    {
        $this->transition($entryId, $actor, ['DRAFT'], 'SUBMITTED', 'SUBMIT');
    }

    public function approve(int $entryId, string $actor): void
    {
        $this->transition($entryId, $actor, ['SUBMITTED'], 'APPROVED', 'APPROVE', function (object $e) use ($actor) {
            if ($e->requires_approval && $e->created_by === $actor) {
                throw LedgerException::because(LedgerException::SELF_APPROVAL, "entry {$e->id}");
            }

            return ['approved_by' => $actor, 'approved_at_utc' => $this->db->nowUtc()];
        });
    }

    public function cancel(int $entryId, string $actor): void
    {
        $this->transition($entryId, $actor, ['DRAFT', 'SUBMITTED', 'APPROVED'], 'CANCELLED', 'CANCEL');
    }

    /**
     * $hostApproved: the host's own workflow approved this reversal (a correction or cancellation under the host's
     * entry.correct permission), so it posts without the core's maker-checker step, as event vouchers do.
     */
    public function post(int $entryId, string $actor, bool $overrideSoftLock, bool $hostApproved = false): PostedVoucher
    {
        return $this->db->transaction(function () use ($entryId, $actor, $overrideSoftLock, $hostApproved) {
            [$e, $head] = $this->lockEntry($entryId);

            if (in_array($e->status, ['POSTED', 'REVERSED'], true)) {
                throw LedgerException::because(LedgerException::ALREADY_POSTED, (string) $e->voucher_no);
            }
            if ($e->status === 'CANCELLED') {
                throw LedgerException::because(LedgerException::INVALID_STATE, "entry {$entryId} is cancelled");
            }
            // Event vouchers were approved by the host's workflow before the event was sent (PostingEngine).
            $hostApproved = $hostApproved && $e->reversal_of_id !== null;
            if ($e->requires_approval && $e->status !== 'APPROVED' && $e->event_id === null && ! $hostApproved) {
                throw LedgerException::because(LedgerException::NOT_APPROVED, "entry {$entryId} is {$e->status}");
            }

            $period = $this->periods->resolve((int) $e->company_id, $e->nature, $e->voucher_date, (int) $e->period_no === 13);
            $overridden = $this->periods->assertOpen($period, $overrideSoftLock);
            $this->revalidate($e);

            $original = null;
            if ($e->reversal_of_id !== null) {
                $original = $this->db->selectOne('SELECT id, status, voucher_no FROM acc.journal_entry WHERE id = ? FOR UPDATE', [$e->reversal_of_id]);
                if ($original->status !== 'POSTED') {
                    throw LedgerException::because(LedgerException::ALREADY_REVERSED, (string) $original->voucher_no);
                }
            }

            [$number, $seq] = $this->nextNumber($e);
            $this->db->update(
                "UPDATE acc.journal_entry SET status = 'POSTED', voucher_no = ?, voucher_seq = ?, fiscal_period_id = ?,
                    posted_by = ?, posted_at_utc = ?, prev_hash = ?, approved_by = COALESCE(approved_by, ?),
                    approved_at_utc = COALESCE(approved_at_utc, ?)
                 WHERE id = ?",
                [$number, $seq, $period->id, $actor, $this->db->nowUtc(), $head->last_hash,
                    $e->requires_approval ? null : $actor, $e->requires_approval ? null : $this->db->nowUtc(), $entryId]);

            $hash = $this->chain->seal((int) $e->company_id, $entryId, $head->last_hash);
            $companyId = (int) $e->company_id;

            if ($overridden) {
                $this->audit->record($companyId, 'journal_entry', $entryId, 'OVERRIDE', $actor, null, ['period_id' => (int) $period->id, 'status' => 'SOFT_LOCK']);
            }
            $this->audit->record($companyId, 'journal_entry', $entryId, 'POST', $actor, ['status' => $e->status], ['status' => 'POSTED', 'voucher_no' => $number, 'row_hash' => $hash]);

            if ($original !== null) {
                $this->db->update("UPDATE acc.journal_entry SET status = 'REVERSED', reversed_by_id = ? WHERE id = ?", [$entryId, $original->id]);
                $this->audit->record($companyId, 'journal_entry', $original->id, 'REVERSE', $actor, ['status' => 'POSTED'], ['status' => 'REVERSED', 'reversed_by' => $number]);
            }

            return new PostedVoucher($entryId, $number, $hash);
        });
    }

    public function reverse(int $entryId, string $date, string $reason, string $actor): int
    {
        return $this->db->transaction(function () use ($entryId, $date, $reason, $actor) {
            [$e] = $this->lockEntry($entryId);

            if ($e->status === 'REVERSED') {
                throw LedgerException::because(LedgerException::ALREADY_REVERSED, (string) $e->voucher_no);
            }
            if ($e->status !== 'POSTED') {
                throw LedgerException::because(LedgerException::INVALID_STATE, "only posted vouchers can be reversed, entry {$entryId} is {$e->status}");
            }
            $pending = $this->db->selectOne("SELECT id FROM acc.journal_entry WHERE reversal_of_id = ? AND status <> 'CANCELLED'", [$entryId]);
            if ($pending !== null) {
                throw LedgerException::because(LedgerException::ALREADY_REVERSED, "reversal {$pending->id} is pending");
            }

            $lines = array_map(fn (object $l) => new VoucherLine(
                account: $l->account, debit: $this->positive($l->credit), credit: $this->positive($l->debit),
                party: $l->party, costCentre: $l->cost_centre, fund: $l->fund, billRef: $l->bill_ref, dueDate: $l->due_date,
                instrumentType: $l->instrument_type, instrumentNo: $l->instrument_no, instrumentDate: $l->instrument_date,
                narration: $l->line_narration, taxBase: $l->tax_base,
            ), $this->storedLines($entryId));

            $draft = new VoucherDraft(
                companyId: (int) $e->company_id,
                voucherType: 'RV',
                date: $date,
                narration: mb_substr("Reversal of {$e->voucher_no}: {$reason}", 0, 500),
                lines: $lines,
                reference: $e->voucher_no,
                sourceModule: $e->source_module ?? 'GL',
                sourceDocType: 'journal_entry',
                sourceDocId: (string) $entryId,
            );

            return $this->createDraft($draft, $actor, reversalOf: $entryId, status: 'SUBMITTED');
        });
    }

    public function reverseAndPost(int $entryId, string $date, string $reason, string $actor, bool $overrideSoftLock): PostedVoucher
    {
        return $this->db->transaction(fn () => $this->post($this->reverse($entryId, $date, $reason, $actor), $actor, $overrideSoftLock, hostApproved: true));
    }

    // --- validation -------------------------------------------------------------------------------------------

    /**
     * Resolve codes to ids and apply the line rules (spec §4 rules 1, 2, 6, 7; docs/01 M5).
     *
     * @return list<array<string, mixed>>
     */
    private function resolveLines(VoucherDraft $draft, bool $fundAccounting, bool $manual): array
    {
        if (count($draft->lines) < 2) {
            throw LedgerException::because(LedgerException::NO_LINES, 'a voucher needs at least two lines');
        }

        $accounts = $this->byCode('SELECT * FROM acc.account WHERE company_id = ? AND code IN', $draft->companyId, array_map(fn ($l) => $l->account, $draft->lines));
        $parties = $this->byCode('SELECT * FROM acc.party WHERE company_id = ? AND code IN', $draft->companyId, array_map(fn ($l) => $l->party, $draft->lines));
        $centres = $this->byCode('SELECT * FROM acc.cost_centre WHERE company_id = ? AND code IN', $draft->companyId, array_map(fn ($l) => $l->costCentre, $draft->lines));
        $funds = $this->byCode('SELECT * FROM acc.fund WHERE company_id = ? AND code IN', $draft->companyId, array_map(fn ($l) => $l->fund, $draft->lines));
        $fundRules = $this->fundRules(array_map(fn ($f) => (int) $f->id, array_values($funds)));

        $resolved = [];
        foreach ($draft->lines as $i => $line) {
            $n = $i + 1;
            $debit = Money::of($line->debit);
            $credit = Money::of($line->credit);
            if ($debit->isNegative() || $credit->isNegative() || $debit->isPositive() === $credit->isPositive()) {
                throw LedgerException::because(LedgerException::INVALID_LINE, "line {$n}: exactly one of debit or credit must be positive");
            }

            $account = $accounts[$line->account] ?? throw LedgerException::because(LedgerException::UNKNOWN_REFERENCE, "line {$n}: account {$line->account}");
            $party = $this->lookup($parties, $line->party, "line {$n}: party");
            $centre = $this->lookup($centres, $line->costCentre, "line {$n}: cost centre");
            $fund = $this->lookup($funds, $line->fund, "line {$n}: fund");

            $this->checkLine($n, $account, $party, $centre, $manual && ($draft->sourceModule ?? 'GL') === 'GL');
            $this->checkFund($n, $account, $fund, $fundAccounting, $fundRules);

            $resolved[] = [
                'account' => $account, 'account_id' => $account->id, 'party_id' => $party?->id,
                'cost_centre_id' => $centre?->id, 'fund_id' => $fund?->id, 'raw_debit' => $debit, 'raw_credit' => $credit,
                'tax_base' => $line->taxBase, 'bill_ref' => $line->billRef, 'due_date' => $line->dueDate,
                'instrument_type' => $line->instrumentType, 'instrument_no' => $line->instrumentNo,
                'instrument_date' => $line->instrumentDate, 'narration' => $line->narration,
            ];
        }

        return $resolved;
    }

    /** $manual: a voucher keyed in by hand (source GL, no business event), which allow_manual = false forbids. */
    private function checkLine(int $n, object $account, ?object $party, ?object $centre, bool $manual): void
    {
        if ($account->is_group) {
            throw LedgerException::because(LedgerException::GROUP_ACCOUNT, "line {$n}: {$account->code} is a group");
        }
        if (! $account->is_active) {
            throw LedgerException::because(LedgerException::INACTIVE_ACCOUNT, "line {$n}: {$account->code}");
        }
        if ($account->is_control && ($party === null || $party->party_type !== $account->party_type)) {
            throw LedgerException::because(LedgerException::PARTY_REQUIRED, "line {$n}: {$account->code} needs a {$account->party_type} party");
        }
        if ($account->cost_centre_rule === 'REQUIRED' && $centre === null) {
            throw LedgerException::because(LedgerException::COST_CENTRE_REQUIRED, "line {$n}: {$account->code}");
        }
        if (! $account->allow_manual && $manual) {
            throw LedgerException::because(LedgerException::MANUAL_NOT_ALLOWED, "line {$n}: {$account->code} takes postings from its module only");
        }
    }

    /**
     * Fund rules (docs/04 P2, docs/07 §3.3): with fund accounting on, ledgers with fund_rule REQUIRED need a fund;
     * a fund balance ledger takes only its own fund; a restricted or endowment fund with allowed ledgers may use
     * only those among income and expense ledgers.
     *
     * @param  array<int, list<int>>  $fundRules  fund id => allowed account ids
     */
    private function checkFund(int $n, object $account, ?object $fund, bool $fundAccounting, array $fundRules): void
    {
        if ($fund === null) {
            if ($fundAccounting && $account->fund_rule === 'REQUIRED') {
                throw LedgerException::because(LedgerException::FUND_REQUIRED, "line {$n}: {$account->code}");
            }

            return;
        }
        if (! $fund->is_active) {
            throw LedgerException::because(LedgerException::FUND_INACTIVE, "line {$n}: fund {$fund->code}");
        }
        if ($account->sub_type === 'FUND_BALANCE' && (int) $account->id !== (int) $fund->balance_account_id) {
            throw LedgerException::because(LedgerException::FUND_RESTRICTED, "line {$n}: {$account->code} is not the balance ledger of fund {$fund->code}");
        }
        $allowed = $fundRules[(int) $fund->id] ?? [];
        if ($fund->restriction !== 'UNRESTRICTED' && in_array($account->class, ['INCOME', 'EXPENSE'], true)
            && $allowed !== [] && ! in_array((int) $account->id, $allowed, true)) {
            throw LedgerException::because(LedgerException::FUND_RESTRICTED, "line {$n}: fund {$fund->code} may not use {$account->code}");
        }
    }

    /**
     * @param  list<int>  $fundIds
     * @return array<int, list<int>>
     */
    private function fundRules(array $fundIds): array
    {
        if ($fundIds === []) {
            return [];
        }
        $rules = [];
        foreach ($this->db->select('SELECT fund_id, account_id FROM acc.fund_account_rule WHERE fund_id IN ('.implode(',', array_fill(0, count($fundIds), '?')).')', $fundIds) as $r) {
            $rules[(int) $r->fund_id][] = (int) $r->account_id;
        }

        return $rules;
    }

    /**
     * Round every line to the currency's minor units, half away from zero. Raw totals must balance; a difference
     * that rounding alone creates goes to the ROUNDING ledger up to the tolerance.
     *
     * @param  list<array<string, mixed>>  $lines
     * @return list<array<string, mixed>>
     */
    private function balance(int $companyId, array $lines, int $minorUnits): array
    {
        $rawDr = $rawCr = $dr = $cr = BigDecimal::zero();
        foreach ($lines as &$l) {
            $rawDr = $rawDr->plus($l['raw_debit']);
            $rawCr = $rawCr->plus($l['raw_credit']);
            $l['debit'] = Money::round($l['raw_debit'], $minorUnits);
            $l['credit'] = Money::round($l['raw_credit'], $minorUnits);
            if ($l['debit']->isZero() && $l['credit']->isZero()) {
                throw LedgerException::because(LedgerException::INVALID_LINE, 'a line rounds to zero');
            }
            $dr = $dr->plus($l['debit']);
            $cr = $cr->plus($l['credit']);
        }
        unset($l);

        if (! $rawDr->isEqualTo($rawCr)) {
            throw LedgerException::because(LedgerException::UNBALANCED, "debit {$rawDr}, credit {$rawCr}");
        }

        $difference = $dr->minus($cr);
        if ($difference->isZero()) {
            return $lines;
        }
        if ($difference->abs()->isGreaterThan(self::ROUNDING_TOLERANCE)) {
            throw LedgerException::because(LedgerException::ROUNDING_OVER_TOLERANCE, (string) $difference);
        }

        $rounding = $this->db->selectOne(
            "SELECT id FROM acc.account WHERE company_id = ? AND sub_type = 'ROUNDING' AND is_group = FALSE AND is_active = TRUE ORDER BY code LIMIT 1", [$companyId])
            ?? throw LedgerException::because(LedgerException::UNKNOWN_REFERENCE, 'no ROUNDING ledger');

        // With fund accounting the rounding ledger needs a fund: the company's default fund takes the difference.
        $defaultFund = $this->db->selectOne('SELECT id FROM acc.fund WHERE company_id = ? AND is_default = TRUE AND is_active = TRUE', [$companyId])?->id;

        $lines[] = [
            'account_id' => $rounding->id, 'party_id' => null, 'cost_centre_id' => null, 'fund_id' => $defaultFund,
            'debit' => $difference->isNegative() ? $difference->abs() : BigDecimal::zero(),
            'credit' => $difference->isPositive() ? $difference : BigDecimal::zero(),
            'tax_base' => null, 'bill_ref' => null, 'due_date' => null, 'instrument_type' => null,
            'instrument_no' => null, 'instrument_date' => null, 'narration' => 'Rounding',
        ];

        return $lines;
    }

    /** At posting: the chart may have changed since the draft, and stored lines must still balance. */
    private function revalidate(object $e): void
    {
        $rows = $this->db->select(
            'SELECT l.line_no, l.debit, l.credit, a.*, p.party_type AS line_party_type, p.id AS line_party_id, l.cost_centre_id AS line_cc,
                    l.fund_id AS line_fund_id
             FROM acc.journal_line l JOIN acc.account a ON a.id = l.account_id LEFT JOIN acc.party p ON p.id = l.party_id
             WHERE l.entry_id = ? ORDER BY l.line_no', [$e->id]);

        $fundIds = array_values(array_unique(array_filter(array_map(fn ($r) => $r->line_fund_id === null ? null : (int) $r->line_fund_id, $rows))));
        $funds = $fundIds === [] ? [] : array_column(array_map(fn ($f) => ['id' => (int) $f->id, 'row' => $f],
            $this->db->select('SELECT * FROM acc.fund WHERE id IN ('.implode(',', array_fill(0, count($fundIds), '?')).')', $fundIds)), 'row', 'id');
        $fundRules = $this->fundRules($fundIds);
        $fundAccounting = (bool) $this->db->selectOne('SELECT fund_accounting FROM acc.company WHERE id = ?', [$e->company_id])->fund_accounting;
        $manual = $e->event_id === null && ($e->source_module ?? 'GL') === 'GL';

        $dr = $cr = BigDecimal::zero();
        foreach ($rows as $r) {
            $party = $r->line_party_id === null ? null : (object) ['party_type' => $r->line_party_type];
            $centre = $r->line_cc === null ? null : (object) ['id' => $r->line_cc];
            $this->checkLine((int) $r->line_no, $r, $party, $centre, $manual);
            $this->checkFund((int) $r->line_no, $r, $r->line_fund_id === null ? null : $funds[(int) $r->line_fund_id], $fundAccounting, $fundRules);
            $dr = $dr->plus(Money::of($r->debit));
            $cr = $cr->plus(Money::of($r->credit));
        }
        if (count($rows) < 2) {
            throw LedgerException::because(LedgerException::NO_LINES, "entry {$e->id}");
        }
        if (! $dr->isEqualTo($cr)) {
            throw LedgerException::because(LedgerException::UNBALANCED, "entry {$e->id}: debit {$dr}, credit {$cr}");
        }
    }

    // --- helpers ----------------------------------------------------------------------------------------------

    /** @return array{0: object, 1: object} the entry with its type, and the locked chain head */
    private function lockEntry(int $entryId): array
    {
        $companyId = $this->db->selectOne('SELECT company_id FROM acc.journal_entry WHERE id = ?', [$entryId])?->company_id
            ?? throw LedgerException::because(LedgerException::NOT_FOUND, "entry {$entryId}");

        $head = $this->chain->lockHead((int) $companyId);
        $entry = $this->db->selectOne(
            'SELECT e.*, vt.code AS type_code, vt.nature, vt.number_format, vt.requires_approval, p.period_no, p.fiscal_year_id
             FROM acc.journal_entry e
             JOIN acc.voucher_type vt  ON vt.id = e.voucher_type_id
             JOIN acc.fiscal_period p  ON p.id = e.fiscal_period_id
             WHERE e.id = ? FOR UPDATE OF e', [$entryId]);

        return [$entry, $head];
    }

    /**
     * @param  list<string>  $from
     * @param  null|callable(object): array<string, mixed>  $extra
     */
    private function transition(int $entryId, string $actor, array $from, string $to, string $action, ?callable $extra = null): void
    {
        $this->db->transaction(function () use ($entryId, $actor, $from, $to, $action, $extra) {
            [$e] = $this->lockEntry($entryId);
            if (in_array($e->status, ['POSTED', 'REVERSED'], true)) {
                throw LedgerException::because(LedgerException::ALREADY_POSTED, (string) $e->voucher_no);
            }
            if (! in_array($e->status, $from, true)) {
                throw LedgerException::because(LedgerException::INVALID_STATE, "entry {$entryId} is {$e->status}");
            }

            $set = ['status' => $to] + ($extra ? $extra($e) : []);
            $columns = implode(', ', array_map(fn ($c) => "{$c} = ?", array_keys($set)));
            $this->db->update("UPDATE acc.journal_entry SET {$columns} WHERE id = ?", [...array_values($set), $entryId]);
            $this->audit->record((int) $e->company_id, 'journal_entry', $entryId, $action, $actor, ['status' => $e->status], ['status' => $to]);
        });
    }

    /** @return array{0: string, 1: int} */
    private function nextNumber(object $e): array
    {
        $year = $this->db->selectOne('SELECT start_date, end_date FROM acc.fiscal_year WHERE id = ?', [$e->fiscal_year_id]);
        $this->db->insertMissing('number_sequence',
            ['company_id' => $e->company_id, 'voucher_type_id' => $e->voucher_type_id, 'fiscal_year_id' => $e->fiscal_year_id], ['next_value' => 1]);
        $seq = (int) $this->db->selectOne(
            'SELECT next_value FROM acc.number_sequence WHERE company_id = ? AND voucher_type_id = ? AND fiscal_year_id = ? FOR UPDATE',
            [$e->company_id, $e->voucher_type_id, $e->fiscal_year_id])->next_value;
        $this->db->update(
            'UPDATE acc.number_sequence SET next_value = next_value + 1 WHERE company_id = ? AND voucher_type_id = ? AND fiscal_year_id = ?',
            [$e->company_id, $e->voucher_type_id, $e->fiscal_year_id]);

        $fy = substr($year->start_date, 2, 2).substr($year->end_date, 2, 2);
        $number = preg_replace_callback('/\{seq:(\d+)\}/', fn ($m) => str_pad((string) $seq, (int) $m[1], '0', STR_PAD_LEFT),
            strtr($e->number_format, ['{code}' => $e->type_code, '{fy}' => $fy, '{seq}' => (string) $seq]));

        return [$number, $seq];
    }

    private function voucherType(int $companyId, string $code): object
    {
        return $this->db->selectOne('SELECT * FROM acc.voucher_type WHERE company_id = ? AND code = ?', [$companyId, $code])
            ?? throw LedgerException::because(LedgerException::UNKNOWN_REFERENCE, "voucher type {$code}");
    }

    /** @return list<object> */
    private function storedLines(int $entryId): array
    {
        return $this->db->select(
            'SELECT l.*, a.code AS account, p.code AS party, cc.code AS cost_centre, f.code AS fund
             FROM acc.journal_line l
             JOIN acc.account a           ON a.id = l.account_id
             LEFT JOIN acc.party p        ON p.id = l.party_id
             LEFT JOIN acc.cost_centre cc ON cc.id = l.cost_centre_id
             LEFT JOIN acc.fund f         ON f.id = l.fund_id
             WHERE l.entry_id = ? ORDER BY l.line_no', [$entryId]);
    }

    /**
     * @param  list<?string>  $codes
     * @return array<string, object>
     */
    private function byCode(string $sql, int $companyId, array $codes): array
    {
        $codes = array_values(array_unique(array_filter($codes, fn ($c) => $c !== null && $c !== '')));
        if ($codes === []) {
            return [];
        }
        $rows = $this->db->select($sql.' ('.implode(',', array_fill(0, count($codes), '?')).')', [$companyId, ...$codes]);

        return array_column(array_map(fn ($r) => ['code' => $r->code, 'row' => $r], $rows), 'row', 'code');
    }

    /** @param  array<string, object>  $rows */
    private function lookup(array $rows, ?string $code, string $what): ?object
    {
        if ($code === null || $code === '') {
            return null;
        }

        return $rows[$code] ?? throw LedgerException::because(LedgerException::UNKNOWN_REFERENCE, "{$what} {$code}");
    }

    private function positive(string $amount): ?string
    {
        return Money::of($amount)->isPositive() ? $amount : null;
    }
}
