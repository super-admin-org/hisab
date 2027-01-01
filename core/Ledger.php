<?php

namespace OpenHisab;

use OpenHisab\Data\PostedVoucher;
use OpenHisab\Data\VoucherDraft;

/**
 * The only way into the accounting core (spec §12). Hosts never write to acc.* tables themselves.
 *
 * Every write runs in one database transaction and either completes or changes nothing; rule breaks throw
 * LedgerException with a typed code. Actors are opaque strings (the host's user id or name). The host sets the
 * company for row-level security before calling; the core also filters by company id itself.
 */
interface Ledger
{
    /** Validate and store a voucher as DRAFT. Amounts are rounded here. Returns the entry id. */
    public function createDraft(VoucherDraft $draft, string $actor): int;

    public function submit(int $entryId, string $actor): void;

    /** @throws LedgerException SELF_APPROVAL when the approver created the voucher and its type needs approval */
    public function approve(int $entryId, string $actor): void;

    /**
     * Assign the number and hash, and make the voucher permanent. A SOFT_LOCK period needs $overrideSoftLock,
     * which is written to the audit log.
     */
    public function post(int $entryId, string $actor, bool $overrideSoftLock = false): PostedVoucher;

    public function cancelDraft(int $entryId, string $actor): void;

    /** Create a SUBMITTED reversal voucher (type RV) with the lines swapped. Posting it marks the original REVERSED. */
    public function reverse(int $entryId, string $date, string $reason, string $actor): int;

    /**
     * Reverse a posted voucher and post the reversal (RV) at once, for the host's correction and cancellation
     * workflow: the host's permission check stands for the approval, as it does for event vouchers. The original
     * becomes REVERSED.
     */
    public function reverseAndPost(int $entryId, string $date, string $reason, string $actor, bool $overrideSoftLock = false): PostedVoucher;

    /**
     * Post a business event through its posting rule (spec §8) in one transaction. A repeated idempotencyKey
     * throws DUPLICATE_EVENT with the first voucher in context['voucher'] and changes nothing.
     *
     * @param  array<string, mixed>  $event  amounts as decimal strings
     */
    public function postEvent(int $companyId, array $event, string $actor, ?string $approver = null, bool $overrideSoftLock = false): PostedVoucher;

    /**
     * The voucher an event would produce, without writing anything (rule dry run, entry preview).
     *
     * @param  array<string, mixed>  $event
     * @return array{voucher_type: string, narration: string, lines: list<array<string, ?string>>}
     */
    public function previewEvent(int $companyId, array $event): array;

    /** Create a fiscal year with periods 0–13 (P5: months before the company's go-live date start LOCKED). */
    public function openFiscalYear(int $companyId, string $code, string $startDate, string $actor): int;

    /** @param  'SOFT_LOCK'|'LOCKED'  $level */
    public function lockPeriod(int $companyId, string $fiscalYear, int $periodNo, string $level, string $actor): void;

    public function unlockPeriod(int $companyId, string $fiscalYear, int $periodNo, string $actor): void;

    /**
     * Trial balance rows: code, name, class, opening, period_dr, period_cr, closing (signed, debit positive).
     *
     * @return list<array<string, string>>
     */
    public function trialBalance(int $companyId, string $from, string $to, bool $includeClosing = false, bool $excludeReversalPairs = false): array;

    /**
     * One ledger with a running balance.
     *
     * @return array{opening: string, lines: list<array<string, mixed>>, closing: string}
     */
    public function ledger(int $companyId, string $account, string $from, string $to): array;

    /**
     * Receipts and payments from the cash analysis by counter-account (docs/08 §2, P8): receipts and payments per
     * ledger and fund, the contra memo, opening and closing balances per money account, and the totals.
     *
     * @return array{receipts: list<array<string, string>>, payments: list<array<string, string>>, contra: list<array<string, string>>, balances: list<array<string, string>>, totals: array<string, string>}
     */
    public function receiptsAndPayments(int $companyId, string $from, string $to): array;

    /**
     * Balance of every fund at a date (docs/04 P2), credit-positive.
     *
     * @return list<array<string, string>>
     */
    public function fundBalances(int $companyId, string $asOf): array;

    /**
     * Movements of every ledger and fund in the range (income and expenditure by fund, docs/08 §4): code, name,
     * class, sub_type, fs_line_code, fund, debit, credit. Closing vouchers are left out.
     *
     * @return list<array<string, string|null>>
     */
    public function movementsByFund(int $companyId, string $from, string $to): array;

    /** @return list<array<string, mixed>> */
    public function dayBook(int $companyId, string $from, string $to, bool $excludeReversalPairs = false): array;

    /**
     * The checks of spec §10.12 plus the hash chains. Each list must be empty.
     *
     * @return array<string, list<array<string, mixed>>>
     */
    public function integrityChecks(int $companyId, ?string $asOf = null): array;
}
