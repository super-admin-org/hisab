<?php

namespace SuperAdmin\Admin\Hisab;

use Illuminate\Support\Carbon;
use InvalidArgumentException;
use OpenHisab\Ledger;
use OpenHisab\Support\Money;

/**
 * Every report as one kind of table, so that the screen, the print, the CSV file and a published statement are the same:
 * columns {label, num}, rows {cells, bold, voucher | account}, and a note.
 */
final class Reports
{
    /** name => [title, what the user chooses] */
    public const ALL = [
        'trial-balance' => ['Trial balance', 'range'],
        'ledger' => ['Ledger', 'range', 'account'],
        'day-book' => ['Day book', 'range'],
        'receipts-payments' => ['Receipts and payments', 'range'],
        'monthly' => ['Monthly statement', 'range'],
        'heads' => ['Heads by month', 'range'],
        'cash-bank' => ['Cash and bank', 'range'],
        'income-expense' => ['Income and expense', 'range'],
        'position' => ['Financial position', 'date'],
        'funds' => ['Funds', 'range'],
        'budget' => ['Budget and actual', 'range'],
        'party' => ['Party statement', 'range', 'party'],
        'dues' => ['Dues', 'date'],
        'receipts' => ['Receipt register', 'range'],
        'audit' => ['Change log', 'range'],
    ];

    private const AUDIT_ROWS = 1000;

    public function __construct(private Books $books, private Ledger $ledger, private Budgets $budgets) {}

    /**
     * @param  array{from?: string, to?: string, account?: ?string, party?: ?string}  $p  a report on a day uses "to"
     * @return array{columns: list<array{label: string, num: bool}>, rows: list<array<string, mixed>>, note: ?string}
     */
    public function make(string $report, array $p): array
    {
        $from = $p['from'] ?? $p['to'];
        if ($from > $p['to']) {
            throw new InvalidArgumentException(__('The first day is after the last day.'));
        }

        return match ($report) {
            'trial-balance' => $this->trialBalance($from, $p['to']),
            'ledger' => $this->ledgerLines((string) ($p['account'] ?? ''), $from, $p['to']),
            'day-book' => $this->dayBook($from, $p['to']),
            'receipts-payments' => $this->receiptsPayments($from, $p['to'], false),
            'monthly' => $this->receiptsPayments($from, $p['to'], true),
            'heads' => $this->heads($from, $p['to']),
            'cash-bank' => $this->cashBank($from, $p['to']),
            'income-expense' => $this->incomeExpense($from, $p['to']),
            'position' => $this->position($p['to']),
            'funds' => $this->funds($from, $p['to']),
            'budget' => $this->budget($from, $p['to']),
            'party' => $this->party((string) ($p['party'] ?? ''), $from, $p['to']),
            'dues' => $this->dues($p['to']),
            'receipts' => $this->receipts($from, $p['to']),
            'audit' => $this->audit($from, $p['to']),
        };
    }

    private function table(array $text, array $numbers, array $rows, ?string $note = null): array
    {
        $column = fn (bool $num) => fn (string $label) => ['label' => $label, 'num' => $num];

        return ['columns' => array_merge(array_map($column(false), $text), array_map($column(true), $numbers)), 'rows' => $rows, 'note' => $note];
    }

    private function row(array $cells, bool $bold = false, array $more = []): array
    {
        return ['cells' => $cells, 'bold' => $bold] + $more;
    }

    private static function add(array $rows, string $key): string
    {
        return Money::out(Books::sum(array_column($rows, $key)));
    }

    private static function minus(string $a, string $b): string
    {
        return Money::out(Money::of($a)->minus(Money::of($b)));
    }

    private static function negate(string $a): string
    {
        return self::minus('0', $a);
    }

    private static function isZero(string ...$amounts): bool
    {
        return array_filter($amounts, fn ($a) => ! Money::of($a)->isZero()) === [];
    }

    // --- books ------------------------------------------------------------------------------------------------

    private function trialBalance(string $from, string $to): array
    {
        $data = $this->ledger->trialBalance($this->books->id(), $from, $to);
        $keys = ['opening', 'period_dr', 'period_cr', 'closing'];
        $rows = array_map(fn ($r) => $this->row([$r['code'], $r['name'], ...array_map(fn ($k) => $r[$k], $keys)], false, ['account' => $r['code']]), $data);
        $rows[] = $this->row(['', __('Total'), ...array_map(fn ($k) => self::add($data, $k), $keys)], true);

        return $this->table([__('Code'), __('Ledger')], [__('Opening'), __('Debit'), __('Credit'), __('Closing')], $rows, __('Opening and closing: debit is positive, credit is negative.'));
    }

    private function ledgerLines(string $account, string $from, string $to): array
    {
        $data = $account === '' ? ['opening' => '0', 'lines' => [], 'closing' => '0'] : $this->ledger->ledger($this->books->id(), $account, $from, $to);

        return $this->running($data['opening'], array_map(fn ($r) => [
            $r['voucher_date'], $r['voucher_no'], $r['line_narration'] ?? $r['narration'], $r['debit'], $r['credit'], $r['entry_id'],
        ], $data['lines']));
    }

    /** Lines {date, number, text, debit, credit, voucher id} with a balance after each. */
    private function running(string $opening, array $lines): array
    {
        $balance = Money::of($opening);
        $rows = [$this->row(['', '', __('Opening'), '', '', Money::out($balance)], true)];
        foreach ($lines as [$date, $number, $text, $debit, $credit, $voucher]) {
            $balance = $balance->plus(Money::of($debit))->minus(Money::of($credit));
            $rows[] = $this->row([$date, $number, $text, Money::out($debit), Money::out($credit), Money::out($balance)], false, ['voucher' => $voucher]);
        }
        $rows[] = $this->row(['', '', __('Closing'), '', '', Money::out($balance)], true);

        return $this->table([__('Date'), __('Number'), __('Narration')], [__('Debit'), __('Credit'), __('Balance')], $rows);
    }

    private function dayBook(string $from, string $to): array
    {
        $data = $this->ledger->dayBook($this->books->id(), $from, $to);
        $rows = array_map(fn ($r) => $this->row([$r['voucher_date'], $r['voucher_no'], $r['account'].' '.$r['account_name'], $r['narration'], $r['debit'], $r['credit']],
            false, ['voucher' => $r['entry_id']]), $data);
        $rows[] = $this->row(['', '', __('Total'), '', self::add($data, 'debit'), self::add($data, 'credit')], true);

        return $this->table([__('Date'), __('Number'), __('Ledger'), __('Narration')], [__('Debit'), __('Credit')], $rows);
    }

    private function cashBank(string $from, string $to): array
    {
        $money = $this->books->table('account')->whereIn('sub_type', ['CASH', 'BANK'])->pluck('code')->all();
        $data = array_values(array_filter($this->ledger->trialBalance($this->books->id(), $from, $to), fn ($r) => in_array($r['code'], $money, false)));
        $rows = array_map(fn ($r) => $this->row([$r['code'], $r['name'], $r['opening'], $r['period_dr'], $r['period_cr'], $r['closing']], false, ['account' => $r['code']]), $data);
        $rows[] = $this->row(['', __('Total'), ...array_map(fn ($k) => self::add($data, $k), ['opening', 'period_dr', 'period_cr', 'closing'])], true);

        return $this->table([__('Code'), __('Account')], [__('Opening'), __('Money in'), __('Money out'), __('Closing')], $rows);
    }

    // --- statements -------------------------------------------------------------------------------------------

    /** Receipts and payments, by ledger or by the heads the company made for its statement. */
    private function receiptsPayments(string $from, string $to, bool $byHead): array
    {
        $data = $this->ledger->receiptsAndPayments($this->books->id(), $from, $to);
        $rows = [$this->row(['', __('Opening cash and bank'), $data['totals']['opening']], true)];
        foreach (['receipts' => __('Receipts'), 'payments' => __('Payments')] as $side => $label) {
            $rows[] = $this->row(['', $label, ''], true);
            foreach ($byHead ? $this->group($data[$side], $side) : $data[$side] as $r) {
                $rows[] = $this->row([$r['code'], $r['name'].(empty($r['fund']) ? '' : ' · '.$r['fund']), $r['amount']]);
            }
            $rows[] = $this->row(['', __('Total'), $data['totals'][$side]], true);
        }
        $rows[] = $this->row(['', __('Closing cash and bank'), $data['totals']['closing']], true);
        foreach ($byHead ? $data['balances'] : [] as $b) {
            if (! self::isZero($b['opening'], $b['closing'])) {
                $rows[] = $this->row([$b['code'], $b['name'], $b['closing']]);
            }
        }

        return $this->table([__('Code'), __('Head')], [__('Amount')], $rows);
    }

    /** Put ledgers under their heads, in the order of the heads. A ledger without a head stays as it is. */
    public function group(array $lines, string $side): array
    {
        $db = $this->books->db;
        $heads = $this->books->table('report_head as h')->join($db->name('report_head_account as x'), 'x.head_id', '=', 'h.id')->join($db->name('account as a'), 'a.id', '=', 'x.account_id')
            ->where('h.side', $side === 'receipts' ? 'RECEIPT' : 'PAYMENT')->orderBy('h.sort')->orderBy('h.code')->get(['a.code as account', 'h.code', 'h.name', 'h.sort'])->keyBy('account');
        $groups = [];
        foreach ($lines as $r) {
            $head = $heads[$r['code']] ?? null;
            $key = $head === null ? 'z'.$r['code'] : sprintf('a%010d%s', $head->sort, $head->code);
            $groups[$key] ??= ['code' => $head->code ?? $r['code'], 'name' => $head->name ?? $r['name'], 'amount' => '0'];
            $groups[$key]['amount'] = Money::out(Money::of($groups[$key]['amount'])->plus(Money::of($r['amount'])));
        }
        ksort($groups);

        return array_values($groups);
    }

    private function heads(string $from, string $to): array
    {
        $months = [];
        $found = ['receipts' => [], 'payments' => []];
        for ($m = Carbon::parse($from)->startOfMonth(); $m->toDateString() <= $to; $m->addMonthNoOverflow()) {
            $months[] = $month = $m->format('Y-m');
            if (count($months) > 12) {
                throw new InvalidArgumentException(__('Choose at most twelve months.'));
            }
            $data = $this->ledger->receiptsAndPayments($this->books->id(), max($from, $m->toDateString()), min($to, $m->copy()->endOfMonth()->toDateString()));
            foreach ($found as $side => $_) {
                foreach ($this->group($data[$side], $side) as $r) {
                    $found[$side][$r['code']]['name'] = $r['name'];
                    $found[$side][$r['code']][$month] = $r['amount'];
                }
            }
        }
        $rows = [];
        foreach (['receipts' => __('Receipts'), 'payments' => __('Payments')] as $side => $label) {
            $rows[] = $this->row([$label, ...array_fill(0, count($months) + 1, '')], true);
            foreach ($found[$side] as $r) {
                $rows[] = $this->row([$r['name'], ...array_map(fn ($m) => $r[$m] ?? '0', $months), Money::out(Books::sum(array_intersect_key($r, array_flip($months))))]);
            }
            $totals = array_map(fn ($m) => self::add($found[$side], $m), $months);
            $rows[] = $this->row([__('Total'), ...$totals, Money::out(Books::sum($totals))], true);
        }

        return $this->table([__('Head')], [...$months, __('Total')], $rows);
    }

    private function incomeExpense(string $from, string $to): array
    {
        $data = ['INCOME' => [], 'EXPENSE' => []];
        $funds = [];
        foreach ($this->ledger->movementsByFund($this->books->id(), $from, $to) as $m) {
            if (! isset($data[$m['class']]) || self::isZero($net = $m['class'] === 'INCOME' ? self::minus($m['credit'], $m['debit']) : self::minus($m['debit'], $m['credit']))) {
                continue;
            }
            $fund = (string) $m['fund'];
            $funds[$fund] = $fund === '' ? __('No fund') : $fund;
            $data[$m['class']][$m['code']]['name'] = $m['name'];
            $data[$m['class']][$m['code']]['f'.$fund] = $net;
        }
        ksort($funds);
        $split = $this->books->company()->fund_accounting ? array_keys($funds) : [];
        $line = function (array $r) use ($split, $funds) {
            $all = Money::out(Books::sum(array_map(fn ($f) => $r['f'.$f] ?? '0', array_keys($funds))));

            return [...array_map(fn ($f) => $r['f'.$f] ?? '0', $split), $all];
        };
        $rows = $totals = [];
        foreach (['INCOME' => __('Income'), 'EXPENSE' => __('Expense')] as $class => $label) {
            $rows[] = $this->row(['', $label, ...array_fill(0, count($split) + 1, '')], true);
            ksort($data[$class]);
            foreach ($data[$class] as $code => $r) {
                $rows[] = $this->row([(string) $code, $r['name'], ...$line($r)], false, ['account' => (string) $code]);
            }
            $sums = [];
            foreach ($funds as $f => $_) {
                $sums['f'.$f] = self::add($data[$class], 'f'.$f);
            }
            $totals[$class] = $line($sums);
            $rows[] = $this->row(['', __('Total'), ...$totals[$class]], true);
        }
        $rows[] = $this->row(['', __('Surplus or deficit'), ...array_map(fn ($a, $b) => self::minus($a, $b), $totals['INCOME'], $totals['EXPENSE'])], true);

        return $this->table([__('Code'), __('Ledger')], [...array_map(fn ($f) => $funds[$f], $split), __('Total')], $rows);
    }

    private function position(string $asOf): array
    {
        $start = $this->books->period($asOf)->year_start ?? $asOf;
        $data = array_filter($this->ledger->trialBalance($this->books->id(), $start, $asOf), fn ($r) => ! self::isZero($r['closing']));
        $rows = [];
        $total = [];
        foreach (['ASSET' => __('Assets'), 'LIABILITY' => __('Liabilities'), 'EQUITY' => __('Equity and funds')] as $class => $label) {
            $rows[] = $this->row(['', $label, ''], true);
            $lines = array_filter($data, fn ($r) => $r['class'] === $class);
            foreach ($lines as $r) {
                $rows[] = $this->row([$r['code'], $r['name'], $class === 'ASSET' ? $r['closing'] : self::negate($r['closing'])], false, ['account' => $r['code']]);
            }
            $total[$class] = $class === 'ASSET' ? self::add($lines, 'closing') : self::negate(self::add($lines, 'closing'));
            if ($class === 'EQUITY') {
                // Income less expense of every year that has no closing voucher yet.
                $open = self::minus(self::minus($total['ASSET'], $total['LIABILITY']), $total['EQUITY']);
                $rows[] = $this->row(['', __('Surplus not yet closed'), $open]);
                $total['EQUITY'] = self::minus($total['ASSET'], $total['LIABILITY']);
            }
            $rows[] = $this->row(['', __('Total'), $total[$class]], true);
        }

        return $this->table([__('Code'), __('Ledger')], [__('Amount')], $rows);
    }

    private function funds(string $from, string $to): array
    {
        $before = $this->ledger->fundBalances($this->books->id(), Carbon::parse($from)->subDay()->toDateString());
        $opening = array_column($before, 'balance', 'code');
        $moves = [];
        foreach ($this->ledger->movementsByFund($this->books->id(), $from, $to) as $m) {
            if ($m['fund'] !== null && in_array($m['class'], ['INCOME', 'EXPENSE'], true)) {
                $moves[$m['fund']][] = [$m['class'] => $m['class'] === 'INCOME' ? self::minus($m['credit'], $m['debit']) : self::minus($m['debit'], $m['credit'])];
            }
        }
        $data = [];
        foreach ($this->ledger->fundBalances($this->books->id(), $to) as $f) {
            $r = ['name' => $f['name'], 'opening' => $opening[$f['code']] ?? '0', 'income' => self::add($moves[$f['code']] ?? [], 'INCOME'),
                'expense' => self::add($moves[$f['code']] ?? [], 'EXPENSE'), 'closing' => $f['balance']];
            $r['moved'] = self::minus($r['closing'], self::minus(Money::out(Books::sum([$r['opening'], $r['income']])), $r['expense']));
            $data[$f['code']] = $r;
        }
        $keys = ['opening', 'income', 'expense', 'moved', 'closing'];
        $rows = [];
        foreach ($data as $code => $r) {
            $rows[] = $this->row([(string) $code, $r['name'], ...array_map(fn ($k) => $r[$k], $keys)]);
        }
        $rows[] = $this->row(['', __('Total'), ...array_map(fn ($k) => self::add($data, $k), $keys)], true);

        return $this->table([__('Code'), __('Fund')], [__('Opening'), __('Income'), __('Expense'), __('Transfers and other'), __('Closing')], $rows,
            $this->books->company()->fund_accounting ? null : __('This company does not keep funds.'));
    }

    private function budget(string $from, string $to): array
    {
        $first = $this->books->period($from) ?? throw new InvalidArgumentException(__('No fiscal year covers this date.'));
        $last = $this->books->period($to);
        if ($last === null || $last->fiscal_year_id !== $first->fiscal_year_id) {
            throw new InvalidArgumentException(__('Choose days of one fiscal year.'));
        }
        $budget = $this->budgets->of((int) $first->fiscal_year_id);
        $lines = $budget === null ? [] : $this->budgets->lines((int) $budget->id);
        $actual = $this->budgets->movements($from, $to);
        $rows = [];
        foreach (['INCOME' => __('Income'), 'EXPENSE' => __('Expense')] as $class => $label) {
            $data = [];
            foreach ($this->books->table('account')->where('class', $class)->where('is_group', false)->orderBy('code')->get(['id', 'code', 'name']) as $a) {
                $year = $lines[(int) $a->id] ?? [];
                $done = $actual[(int) $a->id] ?? '0';
                $done = $class === 'INCOME' ? self::negate($done) : $done;
                if ($year === [] && self::isZero($done)) {
                    continue;
                }
                // The months of the range that have their own amount, and a twelfth of a yearly amount for each month.
                $months = range((int) $first->period_no, (int) $last->period_no);
                $part = Books::sum(array_intersect_key($year, array_flip($months)))
                    ->plus(Money::divide(Money::of($year[0] ?? '0')->multipliedBy(count($months)), 12));
                $data[] = ['code' => $a->code, 'name' => $a->name, 'year' => Money::out(Books::sum($year)), 'part' => Money::out($part), 'actual' => $done,
                    'left' => $class === 'INCOME' ? self::minus($done, Money::out($part)) : self::minus(Money::out($part), $done)];
            }
            $rows[] = $this->row(['', $label, '', '', '', ''], true);
            foreach ($data as $r) {
                $rows[] = $this->row(array_values($r), false, ['account' => $r['code']]);
            }
            $rows[] = $this->row(['', __('Total'), ...array_map(fn ($k) => self::add($data, $k), ['year', 'part', 'actual', 'left'])], true);
        }

        return $this->table([__('Code'), __('Ledger')], [__('Budget of the year'), __('Budget of these months'), __('Actual'), __('Better or worse')], $rows,
            $budget === null ? __('This year has no budget.') : ($budget->status === 'APPROVED' ? null : __('The budget is not approved yet.')));
    }

    // --- parties ----------------------------------------------------------------------------------------------

    private function party(string $id, string $from, string $to): array
    {
        $base = 'FROM acc.journal_line l JOIN acc.journal_entry e ON e.id = l.entry_id JOIN acc.party p ON p.id = l.party_id JOIN acc.account a ON a.id = l.account_id
            WHERE p.company_id = ? AND p.id = ? AND e.company_id = p.company_id AND e.status IN (\'POSTED\', \'REVERSED\') ';
        $bind = [$this->books->id(), (int) $id];
        $opening = $this->books->db->selectOne('SELECT SUM(l.debit - l.credit) AS balance '.$base.'AND e.voucher_date < ?', [...$bind, $from])->balance ?? '0';
        $lines = $this->books->db->select('SELECT e.voucher_date, e.voucher_no, e.narration, a.name, l.debit, l.credit, e.id '.$base.'AND e.voucher_date BETWEEN ? AND ? ORDER BY e.voucher_date, l.id', [...$bind, $from, $to]);

        return $this->running((string) $opening, array_map(fn ($l) => [$l->voucher_date, $l->voucher_no, $l->narration.' · '.$l->name, $l->debit, $l->credit, $l->id], $lines));
    }

    private function dues(string $asOf): array
    {
        $db = $this->books->db;
        $data = $this->books->table('charge_demand as d')->join($db->name('party as p'), 'p.id', '=', 'd.party_id')->join($db->name('charge_head as h'), 'h.id', '=', 'd.head_id')
            ->whereIn('d.status', ['OPEN', 'PARTIAL'])->where('d.due_date', '<=', $asOf)->orderBy('p.code')->orderBy('d.month')->orderBy('d.id')
            ->get(['p.code', 'p.name', 'h.name as head', 'd.month', 'd.due_date', 'd.amount', 'd.paid', 'd.waived']);
        $rows = [];
        foreach ($data->groupBy('code') as $code => $of) {
            foreach ($of as $d) {
                $rows[] = $this->row([(string) $code, $d->name, $d->head, $d->month, $d->due_date, Money::out($d->amount), Money::out(Billing::due($d))]);
            }
            $rows[] = $this->row(['', __('Total of :name', ['name' => $of[0]->name]), '', '', '', '', Money::out(Books::sum($of->map(fn ($d) => Money::out(Billing::due($d)))))], true);
        }
        $rows[] = $this->row(['', __('Total'), '', '', '', '', Money::out(Books::sum($data->map(fn ($d) => Money::out(Billing::due($d)))))], true);

        return $this->table([__('Code'), __('Party'), __('For'), __('Month'), __('Due on')], [__('Amount'), __('Due')], $rows);
    }

    private function receipts(string $from, string $to): array
    {
        $data = $this->books->table('receipt')->whereBetween('receipt_date', [$from, $to])->orderBy('receipt_date')->orderBy('id')->get();
        $rows = $data->map(fn ($r) => $this->row([$r->receipt_date, $r->receipt_no, $r->received_from ?? '', $r->purpose,
            $r->status === 'ISSUED' ? '' : __('Cancelled'), $r->status === 'ISSUED' ? Money::out($r->amount) : '0.00'], false, ['receipt' => $r->id]))->all();
        $rows[] = $this->row(['', __('Total'), '', '', '', Money::out(Books::sum($data->where('status', 'ISSUED')->pluck('amount')))], true);

        return $this->table([__('Date'), __('Number'), __('Received from'), __('For'), __('Status')], [__('Amount')], $rows);
    }

    private function audit(string $from, string $to): array
    {
        $data = $this->books->table('audit_log')->where('at_utc', '>=', $from.' 00:00:00')->where('at_utc', '<', Carbon::parse($to)->addDay()->toDateString().' 00:00:00')
            ->orderByDesc('id')->limit(self::AUDIT_ROWS)->get();
        $show = fn (?string $json) => $json === null ? '' : implode(', ', array_map(
            fn ($k, $v) => $k.': '.(is_scalar($v) ? (is_bool($v) ? ($v ? '1' : '0') : $v) : json_encode($v, JSON_UNESCAPED_UNICODE)), array_keys($a = (array) json_decode($json, true)), $a));
        $rows = $data->map(fn ($r) => $this->row([substr((string) $r->at_utc, 0, 19), $r->actor, $r->action, $r->entity.' '.$r->entity_id, $show($r->before_json), $show($r->after_json)]))->all();

        return $this->table([__('Time (UTC)'), __('User'), __('Action'), __('Record'), __('Before'), __('After')], [], $rows,
            count($rows) === self::AUDIT_ROWS ? __('Only the newest :count rows are shown. Choose fewer days.', ['count' => self::AUDIT_ROWS]) : null);
    }

    // --- export -----------------------------------------------------------------------------------------------

    /** For Excel: UTF-8 with its mark, and no cell that a spreadsheet would run as a formula. */
    public static function csv(array $table): string
    {
        return self::csvOf([$table]);
    }

    /** @param  list<string|array<string, mixed>>  $parts  lines of text and tables, as Spreadsheet takes them */
    public static function csvOf(array $parts): string
    {
        $out = fopen('php://temp', 'r+');
        fwrite($out, "\u{FEFF}");
        foreach ($parts as $part) {
            foreach (is_string($part) ? [[$part]] : [array_column($part['columns'], 'label'), ...array_column($part['rows'], 'cells')] as $cells) {
                fputcsv($out, array_map(fn ($c) => preg_match('/^[=+\-@\t\r]/', (string) $c) && ! is_numeric($c) ? "'".$c : $c, $cells), ',', '"', '');
            }
        }
        rewind($out);

        return stream_get_contents($out);
    }
}
