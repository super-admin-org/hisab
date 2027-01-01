<?php

namespace SuperAdmin\Admin\Hisab;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use OpenHisab\Ledger;
use OpenHisab\Support\Money;

/**
 * Money received, paid and moved, entered without debits and credits. An entry waits for approval when the company or
 * its head asks for it. Then it becomes a voucher, and a receipt when the head issues one.
 */
final class Entries
{
    public const KINDS = ['INCOME' => 'Income', 'EXPENSE' => 'Expense', 'TRANSFER' => 'Cash and bank transfer', 'FUND_TRANSFER' => 'Fund transfer'];

    /** Files an entry may carry: extension => MIME types. */
    public const FILES = ['pdf', 'jpg', 'jpeg', 'png', 'webp'];

    public function __construct(
        private Books $books,
        private Ledger $ledger,
        private Billing $billing,
        private CustomFields $fields,
    ) {}

    /**
     * Save a new entry, or change one that is not posted.
     *
     * @param  array<string, mixed>  $data  the form
     * @param  list<UploadedFile>  $files
     *
     * @throws NeedsConfirmation unless $accepted
     */
    public function save(array $data, string $actor, bool $accepted = false, array $files = [], ?int $id = null): int
    {
        foreach ($files as $file) {
            self::extension($file);
        }
        $stored = [];
        try {
            return $this->books->write(function () use ($data, $actor, $accepted, $files, $id, &$stored) {
                $old = $id === null ? null : $this->open($id);
                if ($old === null && ($done = $this->books->table('entry')->where('submission_id', $data['submission_id'])->value('id')) !== null) {
                    return (int) $done;
                }
                $template = $this->template($data, $old);
                $row = $this->row($data, $template);
                $attached = $old === null ? 0 : $this->books->table('attachment')->where('entry_id', $id)->count();
                if ($template !== null && $template->needs_file && $files === [] && $attached === 0) {
                    throw new InvalidArgumentException(__('Attach the bill or paper of this entry.'));
                }
                $warnings = $this->warnings($row, $template, $id);
                if ($warnings !== [] && ! $accepted) {
                    throw new NeedsConfirmation($warnings);
                }
                $row['warnings'] = $warnings === [] ? null : json_encode($warnings, JSON_UNESCAPED_UNICODE);

                if ($old === null) {
                    if (! empty($data['replaces_id'])) {
                        $row['replaces_id'] = $this->books->table('entry')->where('status', 'REVERSED')->where('id', $data['replaces_id'])->value('id');
                    }
                    $id = $this->books->insert('entry', $row + [
                        'submission_id' => $data['submission_id'], 'status' => 'SUBMITTED', 'created_by' => $actor, 'created_at_utc' => $this->books->db->nowUtc(),
                    ]);
                    $this->books->audit('entry', $id, 'CREATE', null, ['kind' => $row['kind'], 'date' => $row['entry_date'], 'amount' => $row['amount']], $actor);
                } else {
                    // Whoever changed it last is its maker, so nobody can approve their own amounts.
                    $this->books->table('entry')->where('id', $id)->update($row + ['status' => 'SUBMITTED', 'created_by' => $actor, 'return_comment' => null]);
                    $this->books->audit('entry', $id, 'UPDATE', ['date' => $old->entry_date, 'amount' => $old->amount, 'by' => $old->created_by],
                        ['date' => $row['entry_date'], 'amount' => $row['amount'], 'by' => $actor], $actor);
                }
                foreach ($files as $file) {
                    $stored[] = $this->attach($id, $file, $actor);
                }
                if (! $this->needsApproval($row, $template)) {
                    $this->post($id, $actor, null);
                }

                return $id;
            });
        } catch (\Throwable $e) {
            self::disk()->delete($stored);
            throw $e;
        }
    }

    public function approve(int $id, string $actor): void
    {
        $this->books->write(function () use ($id, $actor) {
            $entry = $this->waiting($id);
            $this->books->assertSecondPerson($entry->created_by, $actor);
            $this->books->table('entry')->where('id', $id)->update(['approved_by' => $actor, 'approved_at_utc' => $this->books->db->nowUtc()]);
            $this->post($id, $entry->created_by, $actor);
        });
    }

    /** Back to its maker, who changes and sends it again. */
    public function giveBack(int $id, string $comment, string $actor): void
    {
        $this->books->write(function () use ($id, $comment, $actor) {
            $this->waiting($id);
            $this->books->table('entry')->where('id', $id)->update(['status' => 'RETURNED', 'return_comment' => $comment]);
            $this->books->audit('entry', $id, 'RETURN', null, ['comment' => $comment], $actor);
        });
    }

    public function discard(int $id, string $actor): void
    {
        $this->books->write(function () use ($id, $actor) {
            $this->open($id);
            $this->books->table('entry')->where('id', $id)->update(['status' => 'CANCELLED']);
            $this->books->audit('entry', $id, 'CANCEL', null, null, $actor);
        });
    }

    /**
     * Undo a posted entry: its voucher is reversed, its receipt is cancelled, and the dues it paid are open again.
     * The reversal has the date of the entry, or today when that month is closed.
     */
    public function cancel(int $id, string $reason, string $actor): void
    {
        $this->books->write(function () use ($id, $reason, $actor) {
            $entry = $this->books->find('entry', $id);
            if ($entry->status !== 'POSTED') {
                throw new InvalidArgumentException(__('Only a posted entry can be cancelled here.'));
            }
            if ($this->needsApproval((array) $entry, $entry->template_id === null ? null : $this->books->find('entry_template', $entry->template_id))) {
                $this->books->assertSecondPerson($entry->created_by, $actor);
            }
            $date = ($this->books->period($entry->entry_date)->status ?? null) === 'OPEN' ? $entry->entry_date : now()->toDateString();
            $voucher = $this->ledger->reverseAndPost((int) $entry->journal_entry_id, $date, $reason, $actor);
            $this->books->table('entry')->where('id', $id)->update([
                'status' => 'REVERSED', 'reversal_no' => $voucher->number, 'reversed_by' => $actor, 'reverse_reason' => $reason,
            ]);
            $this->books->table('receipt')->where('entry_id', $id)->update(['status' => 'CANCELLED', 'cancel_reason' => $reason]);
            $this->billing->release($id);
            $this->books->audit('entry', $id, 'REVERSE', null, ['reason' => $reason, 'voucher_no' => $voucher->number], $actor);
        });
    }

    public static function disk()
    {
        return Storage::disk(config('hisab.files.disk'));
    }

    // --- checks -----------------------------------------------------------------------------------------------

    private function template(array $data, ?object $old): ?object
    {
        if (! in_array($data['kind'], ['INCOME', 'EXPENSE'], true)) {
            return null;
        }
        $template = $this->books->table('entry_template')->where('kind', $data['kind'])->where('id', $data['template_id'] ?? 0)->first();
        if ($template === null || (! $template->is_active && (int) ($old->template_id ?? 0) !== (int) $template->id)) {
            throw new InvalidArgumentException(__('Choose what the money is for.'));
        }

        return $template;
    }

    /** The entry as it will be stored. Throws when something is wrong or missing. */
    private function row(array $data, ?object $template): array
    {
        $b = $this->books;
        $kind = $data['kind'];
        $pick = function (string $field, $options, string $message, bool $required = true) use (&$data) {
            $value = $data[$field] ?? null;
            if ($value === null || $value === '') {
                if (! $required) {
                    return null;
                }
            } elseif ($options->has($value)) {
                return (int) $value;
            }
            throw new InvalidArgumentException($message);
        };

        $date = (string) $data['date'];
        $period = $b->period($date);
        if ($period === null) {
            throw new InvalidArgumentException(__('No fiscal year covers this date.'));
        }
        if ($period->status !== 'OPEN' || $period->year_status !== 'OPEN') {
            throw new InvalidArgumentException(__('The month of this date is closed.'));
        }
        $limit = (int) $b->setting('backdate_days');
        $reopened = $b->table('month_close')->where('month', substr($date, 0, 7))->whereNotNull('reopened_at')->exists();
        if ($limit > 0 && ! $reopened && $date < now()->subDays($limit)->toDateString()) {
            throw new InvalidArgumentException(__('An entry may be at most :days days old.', ['days' => $limit]));
        }

        $row = [
            'kind' => $kind, 'entry_date' => $date, 'template_id' => $template?->id, 'amount' => $b->amount($data['amount'] ?? null),
            'money_account_id' => null, 'to_money_account_id' => null, 'fund_id' => null, 'to_fund_id' => null, 'party_id' => null, 'cost_centre_id' => null,
            'bill_month' => null, 'instrument_no' => $data['instrument_no'] ?? null, 'reference' => $data['reference'] ?? null,
            'custom_values' => $this->fields->clean('ENTRY', (array) ($data['custom'] ?? [])),
        ];
        $narration = trim((string) ($data['narration'] ?? ''));

        if ($kind === 'FUND_TRANSFER') {
            $row['fund_id'] = $pick('fund_id', $b->funds(), __('Choose the fund that gives.'));
            $row['to_fund_id'] = $pick('to_fund_id', $b->funds(), __('Choose the fund that receives.'));
            if ($row['fund_id'] === $row['to_fund_id']) {
                throw new InvalidArgumentException(__('Choose two different funds.'));
            }
        } else {
            $row['money_account_id'] = $pick('money_account_id', $b->moneyAccounts(), __('Choose a cash or bank account.'));
        }
        if ($kind === 'TRANSFER') {
            $row['to_money_account_id'] = $pick('to_money_account_id', $b->moneyAccounts(), __('Choose the account that receives.'));
            if ($row['to_money_account_id'] === $row['money_account_id']) {
                throw new InvalidArgumentException(__('Choose two different accounts.'));
            }
        }
        if ($template !== null) {
            $account = $b->find('account', $template->account_id);
            $funds = $b->company()->fund_accounting ? $b->funds() : collect();
            $data['fund_id'] = ($data['fund_id'] ?? null) ?: $template->fund_id ?: $b->defaultFund();
            $row['fund_id'] = $funds->isEmpty() ? null : $pick('fund_id', $funds, __('Choose a fund.'), $account->fund_rule === 'REQUIRED');
            if ($template->party_rule !== 'NONE') {
                $row['party_id'] = $pick('party_id', $b->parties($template->party_type), __('Choose a party of the right type.'), $template->party_rule === 'REQUIRED');
            }
            if ($template->cost_centre_rule !== 'NONE') {
                $row['cost_centre_id'] = $pick('cost_centre_id', $b->costCentres(), __('Choose a cost centre.'), $template->cost_centre_rule === 'REQUIRED');
            }
            if ($template->bill_month_rule !== 'NONE') {
                $month = trim((string) ($data['bill_month'] ?? ''));
                if ($month !== '') {
                    Books::monthRange($month);
                    $row['bill_month'] = $month;
                } elseif ($template->bill_month_rule === 'REQUIRED') {
                    throw new InvalidArgumentException(__('Write the month of the bill.'));
                }
            }
            if ($template->needs_narration && $narration === '') {
                throw new InvalidArgumentException(__('Write what the entry is for.'));
            }
        }
        $row['narration'] = $narration !== '' ? $narration
            : ($template === null ? __(self::KINDS[$kind]) : $template->name.($row['bill_month'] ? ', '.$row['bill_month'] : ''));

        return $row;
    }

    /** @return array<string, string> code => text */
    private function warnings(array $row, ?object $template, ?int $ignore): array
    {
        $b = $this->books;
        $warnings = [];

        if ($template !== null && $template->duplicate_check) {
            $days = (int) $b->setting('duplicate_days');
            $other = $b->table('entry')->where('template_id', $template->id)->whereIn('status', ['SUBMITTED', 'POSTED'])->where('id', '<>', $ignore ?? 0)
                ->where(fn ($q) => $row['party_id'] === null ? $q->whereNull('party_id') : $q->where('party_id', $row['party_id']))
                ->when($row['bill_month'], fn ($q) => $q->where('bill_month', $row['bill_month']), fn ($q) => $q->where('amount', $row['amount'])
                    ->whereBetween('entry_date', [Carbon::parse($row['entry_date'])->subDays($days)->toDateString(), Carbon::parse($row['entry_date'])->addDays($days)->toDateString()]))
                ->first(['entry_date', 'voucher_no', 'id']);
            if ($other !== null) {
                $warnings['DUPLICATE'] = __('This looks like entry :entry of :date.', ['entry' => $other->voucher_no ?? '#'.$other->id, 'date' => $other->entry_date]);
            }
        }

        $mode = $b->setting('negative_cash');
        if ($mode !== 'ALLOW' && in_array($row['kind'], ['EXPENSE', 'TRANSFER'], true)) {
            $account = $b->find('account', $row['money_account_id']);
            $after = Money::of($b->balance($account->code, $row['entry_date']))->minus(Money::of($row['amount']));
            if ($after->isNegative()) {
                $text = __(':account would have :amount after this.', ['account' => $account->name, 'amount' => Format::money($after)]);
                if ($mode === 'BLOCK') {
                    throw new InvalidArgumentException($text);
                }
                $warnings['NEGATIVE_CASH'] = $text;
            }
        }

        if ($row['kind'] === 'EXPENSE') {
            $over = app(Budgets::class)->over((int) $template->account_id, $row['entry_date'], $row['amount']);
            if ($over !== null) {
                $warnings['OVER_BUDGET'] = __('This goes over the budget of :budget. Spent so far: :spent.', ['budget' => Format::money($over['budget']), 'spent' => Format::money($over['spent'])]);
            }
        }

        $fund = $row['fund_id'] === null || ! in_array($row['kind'], ['EXPENSE', 'FUND_TRANSFER'], true) ? null : $b->find('fund', $row['fund_id']);
        if ($fund !== null && $fund->restriction !== 'UNRESTRICTED') {
            $balance = collect($this->ledger->fundBalances($b->id(), $row['entry_date']))->firstWhere('code', $fund->code)['balance'] ?? '0';
            if (Money::of($balance)->isLessThan(Money::of($row['amount']))) {
                $warnings['FUND'] = __('Fund :fund has only :amount.', ['fund' => $fund->name, 'amount' => Format::money($balance)]);
            }
        }

        if ($template !== null) {
            $average = $b->table('entry')->where('template_id', $template->id)->where('status', 'POSTED')->where('id', '<>', $ignore ?? 0)
                ->where('entry_date', '>=', Carbon::parse($row['entry_date'])->subYear()->toDateString())->avg('amount');
            if ($average !== null && Money::of($row['amount'])->isGreaterThan(Money::of(Money::out((string) $average))->multipliedBy(5))) {
                $warnings['LARGE'] = __('This is more than five times the usual amount of :average.', ['average' => Format::money((string) $average)]);
            }
        }

        return $warnings;
    }

    private function needsApproval(array $row, ?object $template): bool
    {
        return $this->books->setting('entry_approval') === 'ALL'
            || ($template?->approval_from !== null && ! Money::of($row['amount'])->isLessThan(Money::of($template->approval_from)));
    }

    // --- posting ----------------------------------------------------------------------------------------------

    private function post(int $id, string $maker, ?string $approver): void
    {
        $b = $this->books;
        $e = $b->find('entry', $id);
        $template = $e->template_id === null ? null : $b->find('entry_template', $e->template_id);
        $amount = Money::db(Money::of($e->amount));
        $event = ['idempotencyKey' => 'entry-'.$id, 'date' => $e->entry_date, 'narration' => $e->narration, 'sourceDocType' => 'entry', 'sourceDocId' => (string) $id];
        if ($e->reference !== null) {
            $event['reference'] = $e->reference;
        }
        if ($e->instrument_no !== null) {
            $event['instrument'] = ['type' => 'CHEQUE', 'no' => $e->instrument_no];
        }
        $money = $b->code('account', $e->money_account_id);
        // Money for dues that are in the books already is not income again: it takes them off what the party owes.
        $share = $e->kind === 'INCOME' ? $this->billing->share($e) : null;
        $owed = [];
        foreach ($share['receivables'] ?? [] as $account => $part) {
            $owed[] = ['account' => (string) $account, 'amount' => Money::db($part), 'narration' => $e->narration];
        }
        $rest = Money::of($e->amount)->minus(Books::sum(array_column($owed, 'amount')));
        $event += match ($e->kind) {
            'TRANSFER' => ['event' => 'BANK.CONTRA', 'from' => $money, 'to' => $b->code('account', $e->to_money_account_id), 'amount' => $amount],
            'FUND_TRANSFER' => ['event' => 'FUND.TRANSFER', 'fromFund' => $b->code('fund', $e->fund_id), 'toFund' => $b->code('fund', $e->to_fund_id), 'amount' => $amount],
            default => array_filter([
                'event' => $e->kind === 'INCOME' ? 'GEN.RECEIPT' : 'GEN.PAYMENT', 'bank' => $money, 'total' => $amount, 'party' => $b->code('party', $e->party_id),
                'lines' => array_merge($owed, $rest->isZero() ? [] : [array_filter([
                    'account' => $b->code('account', $template->account_id), 'amount' => Money::db($rest), 'fund' => $b->code('fund', $e->fund_id),
                    'costCentre' => $b->code('cost_centre', $e->cost_centre_id), 'narration' => $e->narration,
                ], fn ($v) => $v !== null)]),
            ], fn ($v) => $v !== null),
        };

        $voucher = $b->post($event, $maker, $approver);
        $b->table('entry')->where('id', $id)->update(['status' => 'POSTED', 'journal_entry_id' => $voucher->id, 'voucher_no' => $voucher->number]);
        if ($template !== null && $e->kind === 'INCOME') {
            if ($template->issues_receipt) {
                $this->receipt($e, $template);
            }
            $this->billing->settle($id, $share);
        }
    }

    private function receipt(object $entry, object $template): void
    {
        $b = $this->books;
        $prefix = $template->receipt_prefix ?: 'MR';
        $year = $b->period($entry->entry_date);
        $key = ['prefix' => $prefix, 'fiscal_year_id' => $year->fiscal_year_id];
        $next = (int) ($b->table('doc_sequence')->where($key)->value('next_value') ?? 1);
        $b->db->table('doc_sequence')->updateOrInsert(['company_id' => $b->id()] + $key, ['next_value' => $next + 1]);

        $from = substr($year->year_start, 2, 2);
        $to = substr($year->year_end, 2, 2);
        $number = sprintf('%s/%s/%05d', $prefix, $from === $to ? $from : $from.$to, $next);
        $b->insert('receipt', [
            'entry_id' => $entry->id, 'receipt_no' => $number, 'receipt_date' => $entry->entry_date, 'amount' => $entry->amount,
            'received_from' => $entry->party_id === null ? null : $b->table('party')->where('id', $entry->party_id)->value('name'),
            'purpose' => $entry->narration, 'verify_key' => Str::lower(Str::random(24)),
        ]);
        if ($entry->replaces_id !== null) {
            $b->table('receipt')->where('entry_id', $entry->replaces_id)->update(['replaced_by_no' => $number]);
        }
    }

    private function attach(int $entry, UploadedFile $file, string $actor): string
    {
        $path = $file->storeAs('hisab/'.$this->books->id(), Str::random(40).'.'.self::extension($file), ['disk' => config('hisab.files.disk')]);
        if ($path === false) {
            throw new InvalidArgumentException(__('The file could not be saved.'));
        }
        $this->books->insert('attachment', [
            'entry_id' => $entry, 'path' => $path, 'name' => mb_substr($file->getClientOriginalName(), 0, 200), 'mime' => (string) $file->getMimeType(),
            'size' => $file->getSize(), 'uploaded_by' => $actor,
        ]);

        return $path;
    }

    /** The type of a file by its content, whatever its name says. */
    private static function extension(UploadedFile $file): string
    {
        $extension = strtolower((string) $file->guessExtension());
        if (! in_array($extension, self::FILES, true)) {
            throw new InvalidArgumentException(__('Only PDF and picture files can be attached.'));
        }

        return $extension;
    }

    /** An entry that may still change. */
    private function open(int $id): object
    {
        $entry = $this->books->find('entry', $id);
        if (! in_array($entry->status, ['SUBMITTED', 'RETURNED'], true)) {
            throw new InvalidArgumentException(__('This entry is finished and cannot change.'));
        }

        return $entry;
    }

    private function waiting(int $id): object
    {
        $entry = $this->books->find('entry', $id);
        if ($entry->status !== 'SUBMITTED') {
            throw new InvalidArgumentException(__('This entry does not wait for approval.'));
        }

        return $entry;
    }
}
