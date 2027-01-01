<?php

namespace OpenHisab;

use Illuminate\Database\ConnectionInterface;
use OpenHisab\Data\PostedVoucher;
use OpenHisab\Data\VoucherDraft;
use OpenHisab\Support\Db;
use OpenHisab\Support\Sql;

/**
 * The PHP port of the core, running in the host's process and database (docs/11 §5).
 */
final class EmbeddedLedger implements Ledger
{
    private VoucherService $vouchers;

    private PeriodService $periods;

    private ReportEngine $reports;

    private IntegrityChecker $integrity;

    private PostingEngine $engine;

    public function __construct(ConnectionInterface|Db $db, string $specPath)
    {
        $db = Db::on($db);
        $sql = new Sql($specPath);
        $chain = new HashChain($db);
        $audit = new AuditLog($db);
        $this->periods = new PeriodService($db, $chain, $audit);
        $this->vouchers = new VoucherService($db, $this->periods, $chain, $audit);
        $this->reports = new ReportEngine($db, $sql);
        $this->integrity = new IntegrityChecker($db, $sql, $chain);
        $this->engine = new PostingEngine($db, new RuleEvaluator($db), $this->vouchers, $chain, $audit);
    }

    public function createDraft(VoucherDraft $draft, string $actor): int
    {
        return $this->vouchers->createDraft($draft, $actor);
    }

    public function submit(int $entryId, string $actor): void
    {
        $this->vouchers->submit($entryId, $actor);
    }

    public function approve(int $entryId, string $actor): void
    {
        $this->vouchers->approve($entryId, $actor);
    }

    public function post(int $entryId, string $actor, bool $overrideSoftLock = false): PostedVoucher
    {
        return $this->vouchers->post($entryId, $actor, $overrideSoftLock);
    }

    public function cancelDraft(int $entryId, string $actor): void
    {
        $this->vouchers->cancel($entryId, $actor);
    }

    public function reverse(int $entryId, string $date, string $reason, string $actor): int
    {
        return $this->vouchers->reverse($entryId, $date, $reason, $actor);
    }

    public function reverseAndPost(int $entryId, string $date, string $reason, string $actor, bool $overrideSoftLock = false): PostedVoucher
    {
        return $this->vouchers->reverseAndPost($entryId, $date, $reason, $actor, $overrideSoftLock);
    }

    public function movementsByFund(int $companyId, string $from, string $to): array
    {
        return $this->reports->movementsByFund($companyId, $from, $to);
    }

    public function postEvent(int $companyId, array $event, string $actor, ?string $approver = null, bool $overrideSoftLock = false): PostedVoucher
    {
        return $this->engine->post($companyId, $event, $actor, $approver, $overrideSoftLock);
    }

    public function previewEvent(int $companyId, array $event): array
    {
        return $this->engine->preview($companyId, $event);
    }

    public function receiptsAndPayments(int $companyId, string $from, string $to): array
    {
        return $this->reports->receiptsAndPayments($companyId, $from, $to);
    }

    public function fundBalances(int $companyId, string $asOf): array
    {
        return $this->reports->fundBalances($companyId, $asOf);
    }

    public function openFiscalYear(int $companyId, string $code, string $startDate, string $actor): int
    {
        return $this->periods->openFiscalYear($companyId, $code, $startDate, $actor);
    }

    public function lockPeriod(int $companyId, string $fiscalYear, int $periodNo, string $level, string $actor): void
    {
        if ($level === 'OPEN') {
            throw LedgerException::because(LedgerException::INVALID_STATE, 'use unlockPeriod');
        }
        $this->periods->setLock($companyId, $fiscalYear, $periodNo, $level, $actor);
    }

    public function unlockPeriod(int $companyId, string $fiscalYear, int $periodNo, string $actor): void
    {
        $this->periods->setLock($companyId, $fiscalYear, $periodNo, 'OPEN', $actor);
    }

    public function trialBalance(int $companyId, string $from, string $to, bool $includeClosing = false, bool $excludeReversalPairs = false): array
    {
        return $this->reports->trialBalance($companyId, $from, $to, $includeClosing, $excludeReversalPairs);
    }

    public function ledger(int $companyId, string $account, string $from, string $to): array
    {
        return $this->reports->ledger($companyId, $account, $from, $to);
    }

    public function dayBook(int $companyId, string $from, string $to, bool $excludeReversalPairs = false): array
    {
        return $this->reports->dayBook($companyId, $from, $to, $excludeReversalPairs);
    }

    public function integrityChecks(int $companyId, ?string $asOf = null): array
    {
        return $this->integrity->run($companyId, $asOf);
    }
}
