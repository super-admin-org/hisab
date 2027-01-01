<?php

namespace OpenHisab;

use OpenHisab\Data\PostedVoucher;
use OpenHisab\Support\Canonical;
use OpenHisab\Support\Db;

/**
 * The event inbox (spec §6.8, §12 PostEvent): records the event under its idempotency key, evaluates its rule and
 * posts the voucher, all in one transaction. A repeated key changes nothing and fails with DUPLICATE_EVENT,
 * carrying the first voucher in the exception's context (spec §13 case 4, docs/09 N9).
 *
 * Event vouchers are approved by the host's workflow before the event is sent ("entry.post_mode = DIRECT"), so
 * they post without the core's maker-checker step. When the host names an approver, it is recorded, and an
 * approver who is also the sender fails with SELF_APPROVAL on types that require approval.
 */
final class PostingEngine
{
    public function __construct(
        private Db $db,
        private RuleEvaluator $evaluator,
        private VoucherService $vouchers,
        private HashChain $chain,
        private AuditLog $audit,
    ) {}

    /** @param  array<string, mixed>  $event */
    public function post(int $companyId, array $event, string $actor, ?string $approver, bool $overrideSoftLock): PostedVoucher
    {
        $eventType = $this->evaluator->eventType($event);
        $key = (string) $event['idempotencyKey'];

        return $this->db->transaction(function () use ($companyId, $event, $actor, $approver, $overrideSoftLock, $eventType, $key) {
            $company = $this->db->selectOne('SELECT code FROM acc.company WHERE id = ?', [$companyId])
                ?? throw LedgerException::because(LedgerException::NOT_FOUND, "company {$companyId}");
            if (isset($event['company']) && (string) $event['company'] !== $company->code) {
                throw LedgerException::because(LedgerException::INVALID_EVENT, "event is for company {$event['company']}, not {$company->code}");
            }

            $this->chain->lockHead($companyId);
            $this->rejectDuplicate($companyId, $key);

            $eventId = $this->db->insertGetId('business_event', [
                'company_id' => $companyId, 'event_type_code' => $eventType->code, 'idempotency_key' => $key,
                'payload' => Canonical::json($event), 'received_at_utc' => $this->db->nowUtc(), 'status' => 'PENDING', 'actor' => $actor,
            ]);

            $draft = $this->evaluator->evaluate($companyId, $event)['draft'];
            $entryId = $this->vouchers->createDraft($draft, $actor, status: $approver === null ? 'SUBMITTED' : 'APPROVED', eventId: $eventId, approver: $approver);
            $posted = $this->vouchers->post($entryId, $actor, $overrideSoftLock);

            $this->db->update("UPDATE acc.business_event SET status = 'POSTED', journal_entry_id = ? WHERE id = ?", [$entryId, $eventId]);
            $this->audit->record($companyId, 'business_event', $eventId, 'POST', $actor, null,
                ['event' => $eventType->code, 'idempotency_key' => $key, 'voucher_no' => $posted->number]);

            return $posted;
        });
    }

    /**
     * The voucher an event would produce, without writing anything (rule dry run, entry preview).
     *
     * @param  array<string, mixed>  $event
     * @return array{voucher_type: string, narration: string, lines: list<array<string, ?string>>}
     */
    public function preview(int $companyId, array $event): array
    {
        $draft = $this->evaluator->evaluate($companyId, $event)['draft'];

        return [
            'voucher_type' => $draft->voucherType,
            'narration' => $draft->narration,
            'lines' => array_map(fn ($l) => [
                'account' => $l->account, 'debit' => $l->debit, 'credit' => $l->credit, 'party' => $l->party,
                'cost_centre' => $l->costCentre, 'fund' => $l->fund, 'bill_ref' => $l->billRef, 'narration' => $l->narration,
            ], $draft->lines),
        ];
    }

    private function rejectDuplicate(int $companyId, string $key): void
    {
        $existing = $this->db->selectOne(
            'SELECT b.id, b.status, e.id AS entry_id, e.voucher_no, e.row_hash
             FROM acc.business_event b LEFT JOIN acc.journal_entry e ON e.id = b.journal_entry_id
             WHERE b.company_id = ? AND b.idempotency_key = ?', [$companyId, $key]);

        if ($existing !== null) {
            $voucher = $existing->entry_id === null ? null : new PostedVoucher((int) $existing->entry_id, (string) $existing->voucher_no, (string) $existing->row_hash);
            throw LedgerException::because(LedgerException::DUPLICATE_EVENT, "idempotency key {$key}"
                .($voucher ? " already posted as {$voucher->number}" : ''), ['event_id' => (int) $existing->id, 'voucher' => $voucher]);
        }
    }
}
