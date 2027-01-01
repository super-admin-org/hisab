<?php

namespace SuperAdmin\Admin\Hisab;

use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use InvalidArgumentException;
use OpenHisab\Support\Money;

/**
 * The lists a company sets up: parties, funds, heads, staff and so on. One page shows them all, from what this class
 * says about each: its fields, its rows and how a row is saved.
 *
 * A field is [label, type, rules, options or null]. Types: text, money, number, date, select, multi, check, area.
 */
final class Setup
{
    public const PAGES = [
        'parties' => 'Parties', 'cost-centres' => 'Cost centres', 'money-accounts' => 'Cash and bank accounts', 'funds' => 'Funds',
        'heads' => 'Income and expense heads', 'report-heads' => 'Statement heads', 'employees' => 'Employees', 'pay-components' => 'Pay components',
        'charge-heads' => 'Heads of dues', 'plans' => 'Plans of dues', 'custom-fields' => 'Extra fields',
    ];

    private const CODE = ['required', 'string', 'max:30', 'regex:/^[A-Za-z0-9._\/-]+$/'];

    private const WORD = ['required', 'string', 'max:20', 'regex:/^[A-Za-z][A-Za-z0-9_]*$/'];

    private const RULES = ['NONE' => 'Not asked', 'OPTIONAL' => 'Optional', 'REQUIRED' => 'Required'];

    /** Lists with a table of their own, where a row is saved as it is. */
    private const PLAIN = ['heads' => 'entry_template', 'pay-components' => 'pay_component', 'charge-heads' => 'charge_head', 'custom-fields' => 'custom_field'];

    public function __construct(private Books $books, private CustomFields $custom, private Payroll $payroll, private Billing $billing) {}

    /** @return array<string, array{0: string, 1: string, 2: array, 3: mixed}> */
    public function fields(string $page): array
    {
        $b = $this->books;
        $name = ['Name', 'text', ['required', 'string', 'max:150'], null];
        $active = ['Active', 'check', [], null];
        $sort = ['Order', 'number', ['nullable', 'integer', 'between:0,9999'], null];
        $texts = fn (array $options) => collect($options)->map(fn ($t) => __($t));

        return match ($page) {
            'parties' => [
                'code' => ['Code', 'text', self::CODE, null], 'name' => $name,
                'party_type' => ['Type', 'select', ['required'], $b->table('party_type')->where('code', '<>', 'EMPLOYEE')->orderBy('name')->pluck('name', 'code')],
                'phone' => ['Phone', 'text', ['nullable', 'string', 'max:30'], null], 'email' => ['Email', 'text', ['nullable', 'email', 'max:150'], null],
                'address' => ['Address', 'text', ['nullable', 'string', 'max:300'], null], 'is_active' => $active,
            ],
            'cost-centres' => [
                'code' => ['Code', 'text', self::CODE, null], 'name' => $name, 'group' => ['Group', 'text', ['required', 'string', 'max:20', 'regex:/^[A-Za-z0-9 _-]+$/'], null],
                'is_active' => $active,
            ],
            'money-accounts' => [
                'code' => ['Code', 'text', ['required', 'string', 'max:20', 'regex:/^[A-Za-z0-9.\-]+$/'], null], 'name' => $name,
                'sub_type' => ['Type', 'select', ['required'], $texts(['CASH' => 'Cash', 'BANK' => 'Bank'])],
                'bank_name' => ['Bank', 'text', ['nullable', 'string', 'max:120'], null], 'branch' => ['Branch', 'text', ['nullable', 'string', 'max:120'], null],
                'account_no' => ['Account number', 'text', ['nullable', 'string', 'max:40'], null], 'custodian' => ['Kept by', 'text', ['nullable', 'string', 'max:120'], null],
                'is_active' => $active,
            ],
            'funds' => [
                'code' => ['Code', 'text', ['required', 'string', 'max:20', 'regex:/^[A-Za-z0-9._\/-]+$/'], null], 'name' => $name,
                'restriction' => ['Use', 'select', ['required'], $texts(['UNRESTRICTED' => 'For anything', 'RESTRICTED' => 'For its purpose only', 'ENDOWMENT' => 'Endowment'])],
                'accounts' => ['May use only these ledgers', 'multi', ['nullable', 'array'], $b->ledgers(['INCOME', 'EXPENSE'])], 'is_active' => $active,
            ],
            'heads' => [
                'code' => ['Code', 'text', self::CODE, null], 'name' => $name, 'kind' => ['Kind', 'select', ['required'], $texts(['INCOME' => 'Income', 'EXPENSE' => 'Expense'])],
                'account_id' => ['Ledger', 'select', ['required'], $b->table('account')->where('is_group', false)->where('is_active', true)->where('is_control', false)
                    ->where(fn ($q) => $q->whereNull('sub_type')->orWhereNotIn('sub_type', ['CASH', 'BANK', 'FUND_BALANCE']))->orderBy('code')->get(['id', 'code', 'name'])
                    ->mapWithKeys(fn ($a) => [$a->id => $a->code.' '.$a->name])],
                'money_account_id' => ['Usual cash or bank account', 'select', ['nullable'], $b->moneyAccounts()],
            ] + ($b->company()->fund_accounting ? ['fund_id' => ['Usual fund', 'select', ['nullable'], $b->funds()]] : []) + [
                'party_rule' => ['Party', 'select', ['required'], $texts(['OPTIONAL' => 'Optional', 'REQUIRED' => 'Required', 'NONE' => 'Not asked'])],
                'party_type' => ['Type of party', 'select', ['nullable'], $b->table('party_type')->orderBy('name')->pluck('name', 'code')],
                'cost_centre_rule' => ['Cost centre', 'select', ['required'], $texts(self::RULES)], 'bill_month_rule' => ['Month of the bill', 'select', ['required'], $texts(self::RULES)],
                'needs_narration' => ['Ask for a text', 'check', [], null], 'needs_file' => ['Ask for a file', 'check', [], null],
                'duplicate_check' => ['Warn when it looks entered twice', 'check', [], null], 'issues_receipt' => ['Give a receipt', 'check', [], null],
                'receipt_prefix' => ['Receipt prefix', 'text', ['nullable', 'string', 'max:6', 'regex:/^[A-Z0-9]+$/'], null],
                'approval_from' => ['Needs approval from this amount', 'money', ['nullable'], null], 'sort' => $sort, 'is_active' => $active,
            ],
            'report-heads' => [
                'code' => ['Code', 'text', self::CODE, null], 'name' => $name, 'side' => ['Side', 'select', ['required'], $texts(['RECEIPT' => 'Receipts', 'PAYMENT' => 'Payments'])],
                'accounts' => ['Ledgers', 'multi', ['required', 'array'], $b->ledgers()], 'sort' => $sort,
            ],
            'employees' => [
                'code' => ['Code', 'text', self::CODE, null], 'name' => $name, 'designation' => ['Designation', 'text', ['required', 'string', 'max:100'], null],
                'join_date' => ['Joined on', 'date', ['nullable', 'date_format:Y-m-d'], null], 'leave_date' => ['Left on', 'date', ['nullable', 'date_format:Y-m-d', 'after_or_equal:join_date'], null],
                'phone' => ['Phone', 'text', ['nullable', 'string', 'max:30'], null],
                'payment_mode' => ['Paid by', 'select', ['required'], $texts(['CASH' => 'Cash', 'BANK' => 'Bank', 'MOBILE' => 'Mobile banking'])],
                'account_no' => ['Account number', 'text', ['nullable', 'string', 'max:40'], null], 'sort' => $sort,
            ] + $this->payFields() + ['is_active' => $active],
            'pay-components' => [
                'code' => ['Code', 'text', self::WORD, null], 'name' => ['Name', 'text', ['required', 'string', 'max:100'], null],
                'kind' => ['Kind', 'select', ['required'], $texts(['EARNING' => 'Earning', 'DEDUCTION' => 'Deduction'])],
                'calc' => ['Amount', 'select', ['required'], $texts(['FIXED' => 'Fixed for each employee', 'ONE_OFF' => 'Typed in each run', 'PERCENT' => 'Percent of another component', 'FORMULA' => 'Formula'])],
                'account_id' => ['Ledger', 'select', ['required'], $b->ledgers(['EXPENSE', 'LIABILITY', 'ASSET'])],
                'base_code' => ['Percent of', 'select', ['nullable', 'required_if:calc,PERCENT'], $b->table('pay_component')->orderBy('sort')->pluck('name', 'code')],
                'rate' => ['Percent', 'text', ['nullable', 'numeric', 'between:0,1000', 'required_if:calc,PERCENT'], null],
                'formula' => ['Formula', 'text', ['nullable', 'string', 'max:300', 'required_if:calc,FORMULA'], null], 'sort' => $sort, 'is_active' => $active,
            ],
            'charge-heads' => [
                'code' => ['Code', 'text', self::CODE, null], 'name' => $name,
                'template_id' => ['Paid with this income head', 'select', ['required'], $this->templates('INCOME')],
                'due_day' => ['Due on day', 'number', ['nullable', 'integer', 'between:1,28'], null], 'is_active' => $active,
            ],
            'plans' => [
                'head_id' => ['Head', 'select', ['required'], $b->table('charge_head')->where('is_active', true)->orderBy('code')->pluck('name', 'id')],
                'party_id' => ['Party', 'select', ['required'], $b->parties()], 'amount' => ['Amount each month', 'money', ['required'], null],
                'effective_from' => ['From', 'date', ['required', 'date_format:Y-m-d'], null], 'effective_to' => ['To', 'date', ['nullable', 'date_format:Y-m-d', 'after_or_equal:effective_from'], null],
                'note' => ['Note', 'text', ['nullable', 'string', 'max:200'], null],
            ],
            'custom-fields' => [
                'code' => ['Code', 'text', self::WORD, null], 'label' => ['Name', 'text', ['required', 'string', 'max:100'], null],
                'entity' => ['Asked on', 'select', ['required'], $texts(['ENTRY' => 'Entries', 'PARTY' => 'Parties'])],
                'type' => ['Kind', 'select', ['required'], $texts(CustomFields::TYPES)], 'options' => ['Choices, with commas', 'area', ['nullable', 'string', 'max:1000', 'required_if:type,SELECT'], null],
                'is_required' => ['Must be filled', 'check', [], null], 'sort' => $sort, 'is_active' => $active,
            ],
        };
    }

    /** What is fixed once the row exists. */
    public function fixed(string $page): array
    {
        return ['code'] + ([
            'parties' => [1 => 'party_type'], 'money-accounts' => [1 => 'sub_type'], 'funds' => [1 => 'restriction'], 'heads' => [1 => 'kind'],
            'pay-components' => [1 => 'kind'], 'custom-fields' => [1 => 'entity', 2 => 'type'], 'plans' => [1 => 'head_id', 2 => 'party_id', 3 => 'amount', 4 => 'effective_from'],
        ][$page] ?? []);
    }

    /** The rows of a list, as the form shows them. */
    public function rows(string $page): Collection
    {
        $b = $this->books;
        $db = $b->db;

        return match ($page) {
            'parties' => $b->table('party as p')->leftJoin($db->name('party_detail as d'), 'd.party_id', '=', 'p.id')->where('p.party_type', '<>', 'EMPLOYEE')->orderBy('p.code')
                ->get(['p.id', 'p.code', 'p.name', 'p.party_type', 'p.is_active', 'd.phone', 'd.email', 'd.address', 'd.custom_values']),
            'cost-centres' => $b->table('cost_centre as c')->join($db->name('cost_category as g'), 'g.id', '=', 'c.category_id')->orderBy('c.code')
                ->get(['c.id', 'c.code', 'c.name', 'c.is_active', 'g.code as group']),
            'money-accounts' => $b->table('account as a')->leftJoin($db->name('money_detail as d'), 'd.account_id', '=', 'a.id')->whereIn('a.sub_type', ['CASH', 'BANK'])->where('a.is_group', false)
                ->orderBy('a.code')->get(['a.id', 'a.code', 'a.name', 'a.sub_type', 'a.is_active', 'd.bank_name', 'd.branch', 'd.account_no', 'd.custodian']),
            'funds' => $this->with('fund_account_rule', 'fund_id', $b->table('fund')->orderBy('code')->get()),
            'report-heads' => $this->with('report_head_account', 'head_id', $b->table('report_head')->orderBy('side')->orderBy('sort')->orderBy('code')->get()),
            'employees' => $this->payroll->employees()->get()->each(function ($e) {
                $e->id = $e->party_id;
                foreach ($this->payroll->pay((int) $e->party_id, '9999-12-31') as $component => $amount) {
                    $e->{'pay_'.$component} = Money::out($amount);
                }
            }),
            'plans' => $b->table('charge_plan')->orderByDesc('effective_from')->orderByDesc('id')->get(),
            default => $b->table(self::PLAIN[$page])->orderBy($page === 'charge-heads' ? 'code' : 'sort')->orderBy('id')->get(),
        };
    }

    /** The validation rules of a form. A choice must be one of its options. */
    public function rules(string $page, bool $new): array
    {
        $rules = [];
        foreach ($this->fields($page) as $name => [, $type, $given, $options]) {
            if (! $new && in_array($name, $this->fixed($page), true)) {
                continue;
            }
            $rules[$name] = match ($type) {
                'select' => array_merge($given, [Rule::in($options->keys()->all())]),
                'money' => array_merge($given, ['string', 'max:30']),
                default => $given,
            };
            if ($type === 'multi') {
                $rules[$name.'.*'] = [Rule::in($options->keys()->all())];
            }
        }

        return array_filter($rules);
    }

    public function save(string $page, array $values, ?int $id, string $actor): int
    {
        return $this->books->write(function () use ($page, $values, $id, $actor) {
            $row = [];
            foreach ($this->fields($page) as $name => [, $type]) {
                if ($id !== null && in_array($name, $this->fixed($page), true)) {
                    continue;
                }
                $value = $values[$name] ?? null;
                $row[$name] = match (true) {
                    $type === 'check' => (bool) $value,
                    $type === 'multi' => array_map('intval', (array) $value),
                    $value === null || $value === '' => $name === 'sort' ? 100 : null,
                    $type === 'money' => $this->books->amount($value, zero: str_starts_with($name, 'pay_')),
                    $type === 'number' => (int) $value,
                    default => $value,
                };
            }
            $table = ['parties' => 'party', 'cost-centres' => 'cost_centre', 'money-accounts' => 'account', 'funds' => 'fund', 'report-heads' => 'report_head',
                'employees' => 'party', 'plans' => 'charge_plan'][$page] ?? self::PLAIN[$page];
            $before = $id === null ? null : (array) $this->books->find($table, $id);
            if ($id === null && isset($row['code'])) {
                $taken = $this->books->table($table)->where('code', $row['code'])->when($page === 'custom-fields', fn ($q) => $q->where('entity', $row['entity']))->exists();
                if ($taken) {
                    throw new InvalidArgumentException(__('Code :code is used already.', ['code' => $row['code']]));
                }
            }

            $id = match ($page) {
                'parties' => $this->party($row, $id, (array) ($values['custom'] ?? [])),
                'cost-centres' => $this->centre($row, $id),
                'money-accounts' => $this->money($row, $id, $actor),
                'funds' => $this->fund($row, $id),
                'report-heads' => $this->head($row, $id),
                'employees' => $this->employee($row, $id, $values['pay_from'] ?? null),
                'plans' => $this->plan($row, $id),
                default => $this->plain($page, $row, $id),
            };
            $this->books->audit($table, $id, $before === null ? 'CREATE' : 'UPDATE',
                $before === null ? null : array_intersect_key($before, $row), $row, $actor);

            return $id;
        });
    }

    /** One head for every income and expense ledger that has none, so that entries can start at once. */
    public function headsFromChart(string $actor): int
    {
        return $this->books->write(function () use ($actor) {
            $made = 0;
            $used = $this->books->table('entry_template')->pluck('code', 'account_id');
            foreach ($this->books->table('account')->whereIn('class', ['INCOME', 'EXPENSE'])->where('is_group', false)->where('is_active', true)->where('allow_manual', true)
                ->where('is_control', false)->orderBy('code')->get() as $a) {
                if (isset($used[$a->id]) || in_array($a->sub_type, ['DEPRECIATION', 'ROUNDING', 'FX_GAIN_LOSS', 'TAX'], true)
                    || $this->books->table('entry_template')->where('code', $a->code)->exists()) {
                    continue;
                }
                $this->books->insert('entry_template', [
                    'code' => $a->code, 'name' => $a->name, 'kind' => $a->class, 'account_id' => $a->id, 'duplicate_check' => true, 'issues_receipt' => $a->class === 'INCOME',
                    'cost_centre_rule' => $a->cost_centre_rule,
                ]);
                $made++;
            }
            $this->books->audit('entry_template', 0, 'CREATE', null, ['count' => $made], $actor);

            return $made;
        });
    }

    public function templates(string $kind): Collection
    {
        return $this->books->table('entry_template')->where('kind', $kind)->where('is_active', true)->orderBy('sort')->orderBy('code')->pluck('name', 'id');
    }

    /** Make a fund with the ledger that holds its balance. */
    public function createFund(string $code, string $name, string $restriction): int
    {
        $b = $this->books;
        $line = ['UNRESTRICTED' => 'BS.EQ.FUND.UNR', 'RESTRICTED' => 'BS.EQ.FUND.RES', 'ENDOWMENT' => 'BS.EQ.FUND.END'][$restriction];
        $line = $b->db->table('fs_line')->where('code', $line)->exists() ? $line : 'BS.EQ.RES';
        $account = ['class' => 'EQUITY', 'normal_side' => 'C', 'cost_centre_rule' => 'OPTIONAL'];
        $group = $b->table('account')->where('is_group', true)->whereIn('id', $b->table('account')->where('sub_type', 'FUND_BALANCE')->select('parent_id'))->first()
            ?? $b->table('account')->where('code', '32')->where('is_group', true)->first();
        $groupId = $group->id ?? $b->insert('account', $account + [
            'code' => '32', 'name' => $this->freeName(__('Fund balances')), 'is_group' => true, 'parent_id' => $b->table('account')->where('code', '3')->value('id'),
        ]);
        $prefix = $group->code ?? '32';
        for ($n = 1; $b->table('account')->where('code', $ledger = $prefix.sprintf('%04d', $n))->exists(); $n++);
        $ledgerId = $b->insert('account', $account + [
            'code' => $ledger, 'name' => $this->freeName(__('Fund: :name', ['name' => $name])), 'is_group' => false, 'parent_id' => $groupId, 'sub_type' => 'FUND_BALANCE',
            'fs_line_code' => $line, 'cf_code' => 'NONCASH', 'fund_rule' => 'REQUIRED',
        ]);

        return $b->insert('fund', [
            'code' => $code, 'name' => $name, 'restriction' => $restriction, 'balance_account_id' => $ledgerId, 'is_default' => ! $b->table('fund')->where('is_default', true)->exists(),
        ]);
    }

    // --- saving -----------------------------------------------------------------------------------------------

    private function plain(string $page, array $row, ?int $id): int
    {
        if ($page === 'pay-components') {
            $class = $this->books->table('account')->where('id', $row['account_id'])->value('class');
            $kind = $row['kind'] ?? $this->books->find('pay_component', $id)->kind;
            if (($kind === 'EARNING') !== ($class === 'EXPENSE')) {
                throw new InvalidArgumentException(__('An earning needs an expense ledger. A deduction needs a ledger of what you owe or are owed.'));
            }
            if ($row['calc'] === 'FORMULA') {
                $names = $this->books->table('pay_component')->pluck('code')->mapWithKeys(fn ($c) => [$c => '1'])->all();
                Formula::evaluate($row['formula'], $names + ['days_worked' => 30, 'days_in_month' => 30]);
            }
        }
        if ($page === 'custom-fields' && ($row['type'] ?? '') === 'SELECT' && CustomFields::choices((object) $row) === []) {
            throw new InvalidArgumentException(__('Write the choices.'));
        }

        return $this->store(self::PLAIN[$page], $row, $id);
    }

    private function store(string $table, array $row, ?int $id): int
    {
        if ($id === null) {
            return $this->books->insert($table, $row);
        }
        $this->books->table($table)->where('id', $id)->update($row);

        return $id;
    }

    private function detail(string $table, string $key, int $id, array $row): void
    {
        $this->books->db->table($table)->updateOrInsert(['company_id' => $this->books->id(), $key => $id], $row);
    }

    private function party(array $row, ?int $id, array $custom): int
    {
        $detail = array_intersect_key($row, array_flip(['phone', 'email', 'address']));
        $id = $this->store('party', array_diff_key($row, $detail), $id);
        $this->detail('party_detail', 'party_id', $id, $detail + ['custom_values' => $this->custom->clean('PARTY', $custom)]);

        return $id;
    }

    private function centre(array $row, ?int $id): int
    {
        $group = strtoupper($row['group']);
        $category = $this->books->table('cost_category')->where('code', $group)->value('id') ?? $this->books->insert('cost_category', ['code' => $group, 'name' => $row['group']]);

        return $this->store('cost_centre', array_diff_key($row, ['group' => 1]) + ['category_id' => $category], $id);
    }

    private function money(array $row, ?int $id, string $actor): int
    {
        $chart = app(Chart::class);
        if ($id === null) {
            $like = $this->books->table('account')->where('sub_type', $row['sub_type'])->where('is_group', false)->orderBy('code')->first()
                ?? $this->books->table('account')->whereIn('sub_type', ['CASH', 'BANK'])->orderBy('code')->first()
                ?? throw new InvalidArgumentException(__('The chart has no cash or bank ledger to copy.'));
            $chart->addLedger($this->books->code('account', $like->parent_id), $row['code'], $row['name'], $actor);
            $id = (int) $this->books->table('account')->where('code', $row['code'])->value('id');
            $this->books->table('account')->where('id', $id)->update(['sub_type' => $row['sub_type']]);
        } else {
            $chart->update((string) $this->books->code('account', $id), $row['name'], $row['is_active'], $actor);
        }
        $this->detail('money_detail', 'account_id', $id, array_intersect_key($row, array_flip(['bank_name', 'branch', 'account_no', 'custodian'])));

        return $id;
    }

    private function fund(array $row, ?int $id): int
    {
        if (! $this->books->company()->fund_accounting) {
            throw new InvalidArgumentException(__('This company does not keep funds.'));
        }
        if ($id === null) {
            $id = $this->createFund($row['code'], $row['name'], $row['restriction']);
        } else {
            $fund = $this->books->find('fund', $id);
            if (! $row['is_active'] && $fund->is_default) {
                throw new InvalidArgumentException(__('The first fund is used when nobody chooses one. It stays on.'));
            }
            if (! $row['is_active'] && ! Money::of(collect(app(\OpenHisab\Ledger::class)->fundBalances($this->books->id(), '9999-12-31'))->firstWhere('code', $fund->code)['balance'] ?? '0')->isZero()) {
                throw new InvalidArgumentException(__('This fund still has money in it.'));
            }
            $this->books->table('fund')->where('id', $id)->update(['name' => $row['name'], 'is_active' => $row['is_active']]);
        }
        $this->books->db->table('fund_account_rule')->where('fund_id', $id)->delete();
        foreach ($row['accounts'] as $account) {
            $this->books->db->table('fund_account_rule')->insert(['fund_id' => $id, 'account_id' => $account]);
        }

        return $id;
    }

    private function head(array $row, ?int $id): int
    {
        $db = $this->books->db;
        $taken = $this->books->table('report_head_account as x')->join($db->name('report_head as h'), 'h.id', '=', 'x.head_id')->join($db->name('account as a'), 'a.id', '=', 'x.account_id')
            ->where('h.side', $row['side'])->where('h.id', '<>', $id ?? 0)->whereIn('x.account_id', $row['accounts'])->value('a.name');
        if ($taken !== null) {
            throw new InvalidArgumentException(__('":name" is under another head of this side.', ['name' => $taken]));
        }
        $id = $this->store('report_head', array_diff_key($row, ['accounts' => 1]), $id);
        $this->books->table('report_head_account')->where('head_id', $id)->delete();
        foreach ($row['accounts'] as $account) {
            $this->books->add('report_head_account', ['head_id' => $id, 'account_id' => $account]);
        }

        return $id;
    }

    private function employee(array $row, ?int $id, ?string $from): int
    {
        $party = array_intersect_key($row, array_flip(['code', 'name', 'is_active']));
        $new = $id === null;
        $id = $this->store('party', $new ? $party + ['party_type' => 'EMPLOYEE'] : $party, $id);
        $this->detail('employee', 'party_id', $id, array_intersect_key($row, array_flip(['designation', 'join_date', 'leave_date', 'payment_mode', 'account_no', 'sort'])));
        $this->detail('party_detail', 'party_id', $id, ['phone' => $row['phone']]);

        $from = $from ?: ($new && $row['join_date'] !== null ? $row['join_date'] : now()->startOfMonth()->toDateString());
        $now = $this->payroll->pay($id, '9999-12-31');
        foreach ($row as $name => $amount) {
            $component = str_starts_with($name, 'pay_') ? (int) substr($name, 4) : 0;
            if ($component > 0 && ! Money::of($amount)->isEqualTo(Money::of($now[$component] ?? '0'))) {
                $this->payroll->setPay($id, $component, $amount ?? '0', $from);
            }
        }

        return $id;
    }

    private function plan(array $row, ?int $id): int
    {
        if ($id === null) {
            return $this->billing->plan((int) $row['head_id'], (int) $row['party_id'], $row['amount'], $row['effective_from'], $row['effective_to'], $row['note']);
        }

        return $this->store('charge_plan', $row, $id);
    }

    /** The fixed pay components as fields of an employee. */
    private function payFields(): array
    {
        return $this->books->table('pay_component')->where('calc', 'FIXED')->where('is_active', true)->orderBy('sort')->orderBy('id')->get()
            ->mapWithKeys(fn ($c) => ['pay_'.$c->id => [$c->name, 'money', ['nullable'], null]])->all();
    }

    /** Add the ledgers of each row, as "accounts". */
    private function with(string $table, string $key, Collection $rows): Collection
    {
        $accounts = $this->books->db->table($table)->whereIn($key, $rows->pluck('id'))->get()->groupBy($key);

        return $rows->each(fn ($r) => $r->accounts = ($accounts[$r->id] ?? collect())->pluck('account_id')->map(fn ($i) => (int) $i)->all());
    }

    private function freeName(string $name): string
    {
        $free = $name;
        for ($n = 2; $this->books->table('account')->where('name', $free)->exists(); $n++) {
            $free = $name.' '.$n;
        }

        return $free;
    }
}
