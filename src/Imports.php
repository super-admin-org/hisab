<?php

namespace SuperAdmin\Admin\Hisab;

use Illuminate\Support\Carbon;
use InvalidArgumentException;
use OpenHisab\Data\VoucherDraft;
use OpenHisab\Data\VoucherLine;
use OpenHisab\Ledger;
use OpenHisab\Support\Money;

/**
 * Lists from a spreadsheet, saved as CSV. Every row is checked first, and nothing is written while one is wrong.
 */
final class Imports
{
    /** kind => columns; the ones with * must be filled */
    public const COLUMNS = [
        'opening' => ['code*', 'debit', 'credit', 'party', 'name'],
        'parties' => ['code*', 'name*', 'type*', 'phone', 'email', 'address'],
        'staff' => ['code*', 'name*', 'designation*', 'join_date', 'phone', 'pay_from'],
        'plans' => ['party*', 'head*', 'amount*', 'from*', 'note'],
    ];

    public const KINDS = ['opening' => 'Opening balances', 'parties' => 'Parties', 'staff' => 'Staff', 'plans' => 'Plans of dues'];

    public function __construct(private Books $books, private Ledger $ledger, private Payroll $payroll, private Billing $billing) {}

    /** @return list<string> */
    public function columns(string $kind): array
    {
        return array_merge(self::COLUMNS[$kind], $kind === 'staff' ? array_values($this->payColumns()) : []);
    }

    /** @return list<array{data: array<string, string>, errors: list<string>}> */
    public function check(string $kind, string $csv): array
    {
        $rows = $this->read($csv, array_map(fn ($c) => rtrim($c, '*'), array_filter($this->columns($kind), fn ($c) => str_ends_with($c, '*'))));
        $seen = [];

        return array_map(function (array $row) use ($kind, &$seen) {
            $errors = [];
            foreach ($this->columns($kind) as $column) {
                if (str_ends_with($column, '*') && ($row[rtrim($column, '*')] ?? '') === '') {
                    $errors[] = __('Column :column is empty.', ['column' => rtrim($column, '*')]);
                }
            }
            $key = implode('|', array_intersect_key($row, array_flip(['opening' => ['code', 'party'], 'plans' => ['party', 'head', 'note']][$kind] ?? ['code'])));
            if (isset($seen[$key])) {
                $errors[] = __('This row is there twice.');
            }
            $seen[$key] = true;
            if ($errors === []) {
                try {
                    $this->parse($kind, $row);
                } catch (InvalidArgumentException $e) {
                    $errors[] = $e->getMessage();
                }
            }

            return ['data' => $row, 'errors' => $errors];
        }, $rows);
    }

    /** Write a checked list. Returns the id of the voucher for opening balances, else the number of rows. */
    public function commit(string $kind, string $csv, string $actor, ?string $date = null): int
    {
        return $this->books->write(function () use ($kind, $csv, $actor, $date) {
            $checked = $this->check($kind, $csv);
            if (array_filter($checked, fn ($r) => $r['errors'] !== []) !== []) {
                throw new InvalidArgumentException(__('Correct the rows with errors first.'));
            }
            $rows = array_map(fn ($r) => $this->parse($kind, $r['data']), $checked);
            if ($kind === 'opening') {
                return $this->opening($rows, $date ?? $this->openingDate(), $actor);
            }
            foreach ($rows as $row) {
                match ($kind) {
                    'parties' => $this->party($row),
                    'staff' => $this->employee($row),
                    'plans' => $this->billing->plan($row['head'], $row['party'], $row['amount'], $row['from'], null, $row['note']),
                };
            }
            $this->books->audit('import', $kind, 'CREATE', null, ['rows' => count($rows)], $actor);

            return count($rows);
        });
    }

    /**
     * Opening balances as one voucher, which another user approves. What is missing on one side goes to the fund or the
     * retained earnings.
     *
     * @param  list<array{code: string, debit: string, credit: string, party: ?string}>  $rows
     */
    public function opening(array $rows, string $date, string $actor): int
    {
        $lines = [];
        $difference = Money::of('0');
        $db = $this->books->db;
        $funds = $this->books->table('fund as f')->join($db->name('account as a'), 'a.id', '=', 'f.balance_account_id')->pluck('f.code', 'a.code');
        foreach ($rows as $r) {
            $debit = Money::of($r['debit']);
            $credit = Money::of($r['credit']);
            if (! $debit->isZero() || ! $credit->isZero()) {
                $lines[] = new VoucherLine($r['code'], $debit->isZero() ? null : $r['debit'], $credit->isZero() ? null : $r['credit'],
                    party: $r['party'] ?? null, fund: $funds[$r['code']] ?? null);
                $difference = $difference->plus($debit)->minus($credit);
            }
        }
        if ($lines === []) {
            throw new InvalidArgumentException(__('Write at least one balance.'));
        }
        if (! $difference->isZero()) {
            [$ledger, $fund] = $this->balancing();
            $amount = Money::db($difference->abs());
            $lines[] = new VoucherLine($ledger, $difference->isNegative() ? $amount : null, $difference->isNegative() ? null : $amount, fund: $fund);
        }
        $id = $this->ledger->createDraft(new VoucherDraft($this->books->id(), 'OP', $date, __('Opening balances'), $lines, sourceModule: 'OPENING'), $actor);
        $this->ledger->submit($id, $actor);

        return $id;
    }

    public function openingDate(): string
    {
        $first = $this->books->table('fiscal_year')->orderBy('start_date')->first();

        return $this->books->company()->go_live_date ?? $first->start_date ?? now()->toDateString();
    }

    /** One row of opening balances, checked. */
    public function openingRow(string $code, ?string $debit, ?string $credit, ?string $party): array
    {
        $account = $this->books->table('account')->where('code', $code)->where('is_group', false)->where('is_active', true)->first()
            ?? throw new InvalidArgumentException(__('Ledger :code is missing or switched off.', ['code' => $code]));
        $row = ['code' => $code, 'debit' => $this->books->amount($debit, zero: true), 'credit' => $this->books->amount($credit, zero: true), 'party' => $party ?: null];
        if (! Money::of($row['debit'])->isZero() && ! Money::of($row['credit'])->isZero()) {
            throw new InvalidArgumentException(__('Fill in debit or credit, not both.'));
        }
        if (in_array($account->class, ['INCOME', 'EXPENSE'], true)) {
            throw new InvalidArgumentException(__('Ledger :code is income or expense. It has no opening balance.', ['code' => $code]));
        }
        if (in_array($account->sub_type, ['CASH', 'BANK'], true) && ! Money::of($row['credit'])->isZero()) {
            throw new InvalidArgumentException(__('Money in hand or in the bank is a debit.'));
        }
        if ($account->is_control || $row['party'] !== null) {
            $found = $this->books->table('party')->where('code', (string) $row['party'])->where('party_type', $account->party_type)->exists();
            if (! $found) {
                throw new InvalidArgumentException(__('Ledger :code needs the code of a party.', ['code' => $code]));
            }
        }

        return $row;
    }

    /** @return array{0: string, 1: ?string} ledger and fund for the difference of the opening balances */
    private function balancing(): array
    {
        $fund = $this->books->defaultFund();
        if ($fund !== null) {
            $fund = $this->books->find('fund', $fund);

            return [(string) $this->books->code('account', $fund->balance_account_id), $fund->code];
        }
        $ledger = $this->books->table('account')->where('sub_type', 'RETAINED_EARNINGS')->where('is_active', true)->orderBy('code')->value('code')
            ?? throw new InvalidArgumentException(__('Debit and credit must be equal.'));

        return [(string) $ledger, null];
    }

    // --- rows -------------------------------------------------------------------------------------------------

    private function parse(string $kind, array $r): array
    {
        $b = $this->books;
        if (in_array($kind, ['parties', 'staff'], true)) {
            if (! preg_match('/^[A-Za-z0-9._\/-]{1,30}$/', $r['code'])) {
                throw new InvalidArgumentException(__('A code has letters, digits and . _ / - only.'));
            }
            $type = $kind === 'staff' ? 'EMPLOYEE' : strtoupper($r['type']);
            if (! $b->table('party_type')->where('code', $type)->exists() || ($kind === 'parties' && $type === 'EMPLOYEE')) {
                throw new InvalidArgumentException(__('Party type :type does not exist here.', ['type' => $type]));
            }
            $old = $b->table('party')->where('code', $r['code'])->first();
            if ($old !== null && $old->party_type !== $type) {
                throw new InvalidArgumentException(__('Code :code belongs to another type of party.', ['code' => $r['code']]));
            }
            foreach (['name' => 200, 'phone' => 30, 'email' => 150, 'address' => 300, 'designation' => 100] as $column => $length) {
                if (mb_strlen($r[$column] ?? '') > $length) {
                    throw new InvalidArgumentException(__('Column :column is too long.', ['column' => $column]));
                }
            }
            $row = ['id' => $old === null ? null : (int) $old->id, 'type' => $type] + $r;
            if ($kind === 'staff') {
                $row['join_date'] = ($r['join_date'] ?? '') === '' ? null : self::date($r['join_date']);
                $row['pay_from'] = ($r['pay_from'] ?? '') === '' ? ($row['join_date'] ?? now()->startOfMonth()->toDateString()) : self::date($r['pay_from']);
                foreach ($this->payColumns() as $id => $column) {
                    if (($r[$column] ?? '') !== '') {
                        $row['pay'][$id] = $b->amount($r[$column], zero: true);
                    }
                }
            }

            return $row;
        }
        if ($kind === 'opening') {
            return $this->openingRow($r['code'], $r['debit'] ?? '', $r['credit'] ?? '', $r['party'] ?? null);
        }

        return [
            'party' => (int) ($b->table('party')->where('code', $r['party'])->value('id') ?? throw new InvalidArgumentException(__('Party :code does not exist.', ['code' => $r['party']]))),
            'head' => (int) ($b->table('charge_head')->where('code', $r['head'])->where('is_active', true)->value('id') ?? throw new InvalidArgumentException(__('Head :code does not exist.', ['code' => $r['head']]))),
            'amount' => $b->amount($r['amount']), 'from' => self::date($r['from']), 'note' => mb_substr($r['note'] ?? '', 0, 200) ?: null,
        ];
    }

    private function party(array $r): int
    {
        $id = $r['id'] ?? $this->books->insert('party', ['code' => $r['code'], 'name' => $r['name'], 'party_type' => $r['type']]);
        $this->books->table('party')->where('id', $id)->update(['name' => $r['name']]);
        $detail = array_filter(array_intersect_key($r, array_flip(['phone', 'email', 'address'])), fn ($v) => $v !== '');
        $this->books->db->insertMissing('party_detail', ['company_id' => $this->books->id(), 'party_id' => $id]);
        if ($detail !== []) {
            $this->books->table('party_detail')->where('party_id', $id)->update($detail);
        }

        return $id;
    }

    private function employee(array $r): void
    {
        $id = $this->party($r);
        $this->books->db->table('employee')->updateOrInsert(['company_id' => $this->books->id(), 'party_id' => $id],
            ['designation' => $r['designation']] + ($r['join_date'] === null ? [] : ['join_date' => $r['join_date']]));
        foreach ($r['pay'] ?? [] as $component => $amount) {
            $this->payroll->setPay($id, $component, $amount, $r['pay_from']);
        }
    }

    /** @return array<int, string> the fixed pay components: id => column */
    private function payColumns(): array
    {
        return $this->books->table('pay_component')->where('calc', 'FIXED')->where('is_active', true)->orderBy('sort')->pluck('code', 'id')->map(fn ($c) => strtolower($c))->all();
    }

    /** @return list<array<string, string>> */
    private function read(string $csv, array $required): array
    {
        $csv = preg_replace('/^\xEF\xBB\xBF/', '', $csv);
        if (! mb_check_encoding($csv, 'UTF-8')) {
            throw new InvalidArgumentException(__('Save the file as "CSV UTF-8" in Excel.'));
        }
        $stream = fopen('php://temp', 'r+');
        fwrite($stream, $csv);
        rewind($stream);
        $separator = substr_count(strtok($csv, "\n") ?: '', ';') > substr_count(strtok($csv, "\n") ?: '', ',') ? ';' : ',';
        $header = null;
        $rows = [];
        while (($cells = fgetcsv($stream, 0, $separator, '"', '')) !== false) {
            $cells = array_map(fn ($c) => trim((string) $c), $cells);
            if (implode('', $cells) === '') {
                continue;
            }
            if ($header === null) {
                $header = array_map(fn ($h) => rtrim(strtolower($h), '*'), $cells);
                if (($missing = array_diff($required, $header)) !== []) {
                    throw new InvalidArgumentException(__('The first line must name these columns: :columns.', ['columns' => implode(', ', $missing)]));
                }

                continue;
            }
            $rows[] = array_combine($header, array_slice(array_pad($cells, count($header), ''), 0, count($header)));
            if (count($rows) > 5000) {
                throw new InvalidArgumentException(__('A file may have at most 5000 rows.'));
            }
        }
        if ($rows === []) {
            throw new InvalidArgumentException(__('The file has no rows.'));
        }

        return $rows;
    }

    private static function date(string $value): string
    {
        $value = Format::latin($value);
        foreach (['Y-m-d', 'd-m-Y', 'd/m/Y'] as $format) {
            if (Carbon::hasFormat($value, $format)) {
                return Carbon::createFromFormat('!'.$format, $value)->toDateString();
            }
        }
        throw new InvalidArgumentException(__('Write the date :date like 2026-08-31.', ['date' => $value]));
    }
}
