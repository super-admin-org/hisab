<?php

namespace OpenHisab;

use DateTimeImmutable;
use OpenHisab\Support\Db;

/**
 * Fiscal years, periods and locks (spec §4 rules 4 and 10, docs/01 M1, docs/04 P5).
 *
 * Every year has periods 0–13: 0 holds the opening voucher, 1–12 are months, 13 holds year-end adjustments and
 * the closing voucher. Periods 0 and 13 are one day long, on the first and last day of the year.
 */
final class PeriodService
{
    public function __construct(
        private Db $db,
        private HashChain $chain,
        private AuditLog $audit,
    ) {}

    public function openFiscalYear(int $companyId, string $code, string $startDate, string $actor): int
    {
        return $this->db->transaction(function () use ($companyId, $code, $startDate, $actor) {
            $company = $this->db->selectOne('SELECT go_live_date FROM acc.company WHERE id = ?', [$companyId])
                ?? throw LedgerException::because(LedgerException::NOT_FOUND, "company {$companyId}");

            $start = new DateTimeImmutable($startDate);
            $end = $start->modify('+12 months -1 day');

            $overlap = $this->db->selectOne(
                'SELECT code FROM acc.fiscal_year WHERE company_id = ? AND start_date <= ? AND end_date >= ?',
                [$companyId, $end->format('Y-m-d'), $start->format('Y-m-d')]);
            if ($overlap !== null) {
                throw LedgerException::because(LedgerException::INVALID_STATE, "overlaps fiscal year {$overlap->code}");
            }

            $this->chain->lockHead($companyId);
            $yearId = $this->db->insertGetId('fiscal_year', [
                'company_id' => $companyId, 'code' => $code, 'start_date' => $start->format('Y-m-d'), 'end_date' => $end->format('Y-m-d'),
            ]);

            // P5: a company that goes live inside the year opens on its go-live date; earlier months start locked.
            $goLive = $company->go_live_date === null ? null : new DateTimeImmutable($company->go_live_date);
            if ($goLive !== null && ($goLive <= $start || $goLive > $end)) {
                $goLive = null;
            }
            $openingDay = $goLive ?? $start;
            $now = $this->db->nowUtc();

            $rows = [[0, $openingDay, $openingDay, 'OPEN']];
            for ($m = 0; $m < 12; $m++) {
                $from = $start->modify("+{$m} months");
                $to = $from->modify('+1 month -1 day');
                $rows[] = [$m + 1, $from, $to, $goLive !== null && $to < $goLive ? 'LOCKED' : 'OPEN'];
            }
            $rows[] = [13, $end, $end, 'OPEN'];

            foreach ($rows as [$no, $from, $to, $status]) {
                $locked = $status === 'LOCKED';
                $this->db->insert(
                    'INSERT INTO acc.fiscal_period (fiscal_year_id, period_no, start_date, end_date, status, locked_by, locked_at_utc)
                     VALUES (?, ?, ?, ?, ?, ?, ?)',
                    [$yearId, $no, $from->format('Y-m-d'), $to->format('Y-m-d'), $status, $locked ? 'system:go-live' : null, $locked ? $now : null]);
            }

            $this->audit->record($companyId, 'fiscal_year', $yearId, 'CREATE', $actor, null,
                ['code' => $code, 'start_date' => $start->format('Y-m-d'), 'end_date' => $end->format('Y-m-d')]);

            return $yearId;
        });
    }

    /** @param  'SOFT_LOCK'|'LOCKED'|'OPEN'  $level */
    public function setLock(int $companyId, string $fiscalYear, int $periodNo, string $level, string $actor): void
    {
        if (! in_array($level, ['SOFT_LOCK', 'LOCKED', 'OPEN'], true)) {
            throw LedgerException::because(LedgerException::INVALID_STATE, "lock level {$level}");
        }

        $this->db->transaction(function () use ($companyId, $fiscalYear, $periodNo, $level, $actor) {
            $this->chain->lockHead($companyId);
            $period = $this->db->selectOne(
                'SELECT p.* FROM acc.fiscal_period p JOIN acc.fiscal_year y ON y.id = p.fiscal_year_id
                 WHERE y.company_id = ? AND y.code = ? AND p.period_no = ? FOR UPDATE OF p',
                [$companyId, $fiscalYear, $periodNo])
                ?? throw LedgerException::because(LedgerException::NO_PERIOD, "{$fiscalYear} period {$periodNo}");

            $open = $level === 'OPEN';
            $this->db->update(
                'UPDATE acc.fiscal_period SET status = ?, locked_by = ?, locked_at_utc = ? WHERE id = ?',
                [$level, $open ? null : $actor, $open ? null : $this->db->nowUtc(), $period->id]);

            $this->audit->record($companyId, 'fiscal_period', $period->id, $open ? 'UNLOCK' : 'LOCK', $actor,
                ['status' => $period->status], ['status' => $level]);
        });
    }

    /**
     * The period a voucher belongs to (docs/01 M1).
     *
     * @return object{id:int, period_no:int, status:string, fiscal_year_id:int, year_status:string, year_start:string, year_end:string, year_code:string}
     */
    public function resolve(int $companyId, string $nature, string $date, bool $yearEnd = false): object
    {
        $select = 'SELECT p.id, p.period_no, p.status, p.fiscal_year_id, y.status AS year_status,
                          y.start_date AS year_start, y.end_date AS year_end, y.code AS year_code
                   FROM acc.fiscal_period p JOIN acc.fiscal_year y ON y.id = p.fiscal_year_id
                   WHERE y.company_id = ? ';

        if ($nature === 'OPENING') {
            // Spec §4 rule 10: period 0 of the company's first fiscal year.
            $period = $this->db->selectOne($select.'AND p.period_no = 0 ORDER BY y.start_date LIMIT 1', [$companyId]);
            if ($period === null || $date < $period->year_start || $date > $period->year_end) {
                throw LedgerException::because(LedgerException::OPENING_RULE, 'opening balances belong to the first fiscal year');
            }

            return $period;
        }

        $period = $nature === 'CLOSING' || $yearEnd
            ? $this->db->selectOne($select.'AND p.period_no = 13 AND ? BETWEEN y.start_date AND y.end_date', [$companyId, $date])
            : $this->db->selectOne($select.'AND p.period_no BETWEEN 1 AND 12 AND ? BETWEEN p.start_date AND p.end_date', [$companyId, $date]);

        return $period ?? throw LedgerException::because(LedgerException::NO_PERIOD, "no fiscal period for {$date}");
    }

    /**
     * Spec §4 rule 4. Returns true when a SOFT_LOCK was overridden, which the caller must log.
     */
    public function assertOpen(object $period, bool $overrideSoftLock): bool
    {
        if ($period->year_status === 'CLOSED' || $period->status === 'LOCKED') {
            throw LedgerException::because(LedgerException::PERIOD_LOCKED, "{$period->year_code} period {$period->period_no}");
        }
        if ($period->status === 'SOFT_LOCK') {
            if (! $overrideSoftLock) {
                throw LedgerException::because(LedgerException::PERIOD_LOCKED, "{$period->year_code} period {$period->period_no} is soft-locked");
            }

            return true;
        }

        return false;
    }
}
