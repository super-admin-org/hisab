<?php

namespace SuperAdmin\Admin\Hisab;

use Illuminate\Support\Collection;
use InvalidArgumentException;
use OpenHisab\Support\Money;

/**
 * Matching a bank ledger with a bank statement: the user ticks the lines that the bank shows, and what is left explains
 * the difference between the two balances.
 */
final class Reconciliations
{
    public function __construct(private Books $books) {}

    public function open(int $accountId, string $date, string $balance, string $actor): int
    {
        return $this->books->write(function () use ($accountId, $date, $balance, $actor) {
            if (! $this->books->moneyAccounts('BANK')->has($accountId)) {
                throw new InvalidArgumentException(__('Choose a bank account.'));
            }
            if ($this->books->table('bank_reconciliation')->where('account_id', $accountId)->where('status', 'DRAFT')->exists()) {
                throw new InvalidArgumentException(__('Finish the open reconciliation of this account first.'));
            }

            return $this->books->insert('bank_reconciliation', [
                'account_id' => $accountId, 'statement_date' => $date, 'statement_balance' => $this->signed($balance), 'prepared_by' => $actor,
            ]);
        });
    }

    /** Lines up to the date of the statement that no other reconciliation has ticked. "cleared" is set on the ticked ones. */
    public function lines(object $r): Collection
    {
        $db = $this->books->db;

        return $db->table('journal_line as l')->join($db->name('journal_entry as e'), 'e.id', '=', 'l.entry_id')
            ->leftJoin($db->name('bank_cleared as c'), 'c.line_id', '=', 'l.id')
            ->where('e.company_id', $this->books->id())->where('l.account_id', $r->account_id)->whereIn('e.status', ['POSTED', 'REVERSED'])
            ->where('e.voucher_date', '<=', $r->statement_date)->where(fn ($q) => $q->whereNull('c.line_id')->orWhere('c.reconciliation_id', $r->id))
            ->orderBy('e.voucher_date')->orderBy('l.id')
            ->get(['l.id', 'e.id as entry_id', 'e.voucher_no', 'e.voucher_date', 'e.narration', 'l.instrument_no', 'l.debit', 'l.credit', 'c.reconciliation_id as cleared']);
    }

    /** @param  list<int|string>  $ticked */
    public function save(int $id, array $ticked, string $balance): void
    {
        $this->books->write(function () use ($id, $ticked, $balance) {
            $r = $this->draft($id);
            $this->books->table('bank_cleared')->where('reconciliation_id', $id)->delete();
            foreach ($this->lines($r)->whereIn('id', $ticked) as $line) {
                $this->books->add('bank_cleared', ['line_id' => $line->id, 'reconciliation_id' => $id]);
            }
            $this->books->table('bank_reconciliation')->where('id', $id)->update(['statement_balance' => $this->signed($balance)]);
        });
    }

    /** @return array<string, string> the statement: bank balance, what is missing on each side, book balance, difference */
    public function statement(object $r, Collection $lines): array
    {
        $open = $lines->whereNull('cleared');
        $deposits = Books::sum($open->pluck('debit'));
        $payments = Books::sum($open->pluck('credit'));
        $bank = Money::of($r->statement_balance);
        $book = Money::of($this->books->balance($this->books->code('account', $r->account_id), $r->statement_date));
        $adjusted = $bank->plus($deposits)->minus($payments);

        return array_map(fn ($v) => Money::out($v), [
            'bank' => $bank, 'deposits' => $deposits, 'payments' => $payments, 'adjusted' => $adjusted, 'book' => $book, 'difference' => $book->minus($adjusted),
        ]);
    }

    public function finish(int $id, string $actor): void
    {
        $this->books->write(function () use ($id, $actor) {
            $r = $this->draft($id);
            if (! Money::of($this->statement($r, $this->lines($r))['difference'])->isZero()) {
                throw new InvalidArgumentException(__('There is still a difference.'));
            }
            $this->books->table('bank_reconciliation')->where('id', $id)->update(['status' => 'FINISHED', 'finished_by' => $actor]);
            $this->books->audit('bank_reconciliation', $id, 'FINISH', null, ['date' => $r->statement_date, 'balance' => $r->statement_balance], $actor);
        });
    }

    public function discard(int $id, string $actor): void
    {
        $this->books->write(function () use ($id, $actor) {
            $this->draft($id);
            $this->books->table('bank_cleared')->where('reconciliation_id', $id)->delete();
            $this->books->table('bank_reconciliation')->where('id', $id)->delete();
            $this->books->audit('bank_reconciliation', $id, 'DELETE', null, null, $actor);
        });
    }

    private function draft(int $id): object
    {
        $r = $this->books->find('bank_reconciliation', $id);
        if ($r->status !== 'DRAFT') {
            throw new InvalidArgumentException(__('This reconciliation is finished.'));
        }

        return $r;
    }

    /** A bank balance may be below zero. */
    private function signed(string $balance): string
    {
        $balance = trim($balance);
        $amount = $this->books->amount(ltrim($balance, '-'), zero: true);

        return str_starts_with($balance, '-') && ! Money::of($amount)->isZero() ? '-'.$amount : $amount;
    }
}
