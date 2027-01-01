<?php

namespace SuperAdmin\Admin\Hisab;

use Brick\Math\BigDecimal;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use OpenHisab\AuditLog;
use OpenHisab\HashChain;
use OpenHisab\Ledger;
use OpenHisab\LedgerException;
use OpenHisab\Setup\RuleLoader;
use OpenHisab\Support\Db;
use OpenHisab\Support\Money;
use Throwable;

/**
 * What every screen of the daily work needs: tables limited to the current company, writes that wait for each other,
 * the audit log, the company's settings, and its accounts, funds and parties.
 */
final class Books
{
    /** name => default. Null: the default depends on the company, see setting(). */
    public const SETTINGS = [
        'address' => '', 'phone' => '', 'logo' => '', 'signatures' => 'Prepared by, Approved by',
        'grouping' => null, 'digits' => 'LATN',
        'entry_approval' => 'ALL', 'self_approval' => false, 'backdate_days' => 0, 'duplicate_days' => 3, 'negative_cash' => 'WARN',
        'payroll_mode' => 'CASH', 'dues_mode' => 'CASH', 'statement_layout' => 0,
    ];

    private ?array $settings = null;

    private ?object $company = null;

    public function __construct(public Db $db, private CurrentCompany $current, private Ledger $ledger) {}

    public function id(): int
    {
        return (int) $this->current->id();
    }

    public function company(): object
    {
        if ($this->company === null || (int) $this->company->id !== $this->id()) {
            $this->company = $this->db->selectOne('SELECT c.*, u.minor_units FROM acc.company c JOIN acc.currency u ON u.code = c.base_currency WHERE c.id = ?', [$this->id()]);
            $this->settings = null;
        }

        return $this->company;
    }

    // --- tables -----------------------------------------------------------------------------------------------

    /** "entry" or "entry as e": the rows of this company only. */
    public function table(string $table): Builder
    {
        $alias = preg_match('/ as (\w+)$/', $table, $m) ? $m[1].'.' : '';

        return $this->db->table($table)->where($alias.'company_id', $this->id());
    }

    public function find(string $table, $id, string $key = 'id'): object
    {
        return $this->table($table)->where($key, $id)->first() ?? abort(404);
    }

    public function insert(string $table, array $values): int
    {
        return $this->db->insertGetId($table, ['company_id' => $this->id()] + $values);
    }

    /** For a table without an id column. */
    public function add(string $table, array $values): void
    {
        $this->db->table($table)->insert(['company_id' => $this->id()] + $values);
    }

    /** Runs alone in this company's books, so what the callback reads stays true until it has written. */
    public function write(Closure $callback): mixed
    {
        return $this->db->transaction(function () use ($callback) {
            (new HashChain($this->db))->lockHead($this->id());

            return $callback();
        });
    }

    /** Call it inside write(). */
    public function audit(string $entity, $id, string $action, ?array $before = null, ?array $after = null, ?string $actor = null): void
    {
        $text = fn (?array $values) => $values === null ? null : array_map(fn ($v) => is_bool($v) || is_array($v) || $v === null ? $v : (string) $v, $values);
        (new AuditLog($this->db))->record($this->id(), $entity, $id, $action, $actor ?? Screens::actor(), $text($before), $text($after));
    }

    // --- settings ---------------------------------------------------------------------------------------------

    public function setting(string $name): mixed
    {
        $company = $this->company();
        $this->settings ??= $this->table('setting')->pluck('value', 'name')->map(fn ($v) => json_decode($v, true))->all();

        return $this->settings[$name] ?? self::SETTINGS[$name] ?? ($name === 'grouping' ? ($company->country_code === 'BD' ? 'SOUTH_ASIAN' : 'INTL') : null);
    }

    public function saveSettings(array $values, ?string $actor = null): void
    {
        $values = array_intersect_key($values, self::SETTINGS);
        $this->write(function () use ($values, $actor) {
            $before = [];
            foreach ($values as $name => $value) {
                $before[$name] = $this->setting($name);
                $this->db->table('setting')->updateOrInsert(['company_id' => $this->id(), 'name' => $name], ['value' => json_encode($value, JSON_UNESCAPED_UNICODE)]);
            }
            $changed = array_filter($values, fn ($v, $k) => $v !== $before[$k], ARRAY_FILTER_USE_BOTH);
            if ($changed !== []) {
                // The picture itself does not belong in the log.
                $short = fn (array $v) => isset($v['logo']) ? array_merge($v, ['logo' => $v['logo'] === '' ? '' : 'sha256:'.hash('sha256', $v['logo'])]) : $v;
                $this->audit('setting', 0, 'UPDATE', $short(array_intersect_key($before, $changed)), $short($changed), $actor);
            }
            $this->settings = null;
        });
    }

    // --- chart ------------------------------------------------------------------------------------------------

    /** Active ledgers: id => "code name". */
    public function ledgers(?array $classes = null): Collection
    {
        return $this->options($this->table('account')->where('is_group', false)->when($classes, fn ($q) => $q->whereIn('class', $classes)));
    }

    /** Active cash and bank ledgers: id => "code name". */
    public function moneyAccounts(?string $type = null): Collection
    {
        return $this->options($this->table('account')->where('is_group', false)->whereIn('sub_type', $type ? [$type] : ['CASH', 'BANK']));
    }

    public function funds(): Collection
    {
        return $this->options($this->table('fund'));
    }

    public function parties(?string $type = null): Collection
    {
        return $this->options($this->table('party')->when($type, fn ($q) => $q->where('party_type', $type)));
    }

    public function costCentres(): Collection
    {
        return $this->options($this->table('cost_centre'));
    }

    private function options(Builder $query): Collection
    {
        return $query->where('is_active', true)->orderBy('code')->get(['id', 'code', 'name'])->mapWithKeys(fn ($r) => [$r->id => $r->code.' '.$r->name]);
    }

    /** The code of a row, for the ledger, which takes codes. */
    public function code(string $table, $id): ?string
    {
        return $id === null ? null : (string) $this->table($table)->where('id', $id)->value('code');
    }

    public function defaultFund(): ?int
    {
        $id = $this->company()->fund_accounting ? $this->table('fund')->where('is_default', true)->where('is_active', true)->value('id') : null;

        return $id === null ? null : (int) $id;
    }

    /** Balance of a ledger at the end of a day, debit positive. Zero before the first fiscal year. */
    public function balance(string $code, string $date): string
    {
        try {
            return $this->ledger->ledger($this->id(), $code, $date, $date)['closing'];
        } catch (LedgerException $e) {
            return '0.00';
        }
    }

    // --- calendar ---------------------------------------------------------------------------------------------

    /** The month period of a date with the code of its year, or null. */
    public function period(string $date): ?object
    {
        return $this->db->selectOne(
            'SELECT p.*, y.code AS year_code, y.start_date AS year_start, y.end_date AS year_end, y.status AS year_status
             FROM acc.fiscal_period p JOIN acc.fiscal_year y ON y.id = p.fiscal_year_id
             WHERE y.company_id = ? AND p.period_no BETWEEN 1 AND 12 AND ? BETWEEN p.start_date AND p.end_date', [$this->id(), $date]);
    }

    /** @return array{0: string, 1: string} first and last day of "2026-08" */
    public static function monthRange(string $month): array
    {
        if (! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) {
            throw new InvalidArgumentException(__('Write the month like 2026-08.'));
        }
        $start = Carbon::parse($month.'-01');

        return [$start->toDateString(), $start->copy()->endOfMonth()->toDateString()];
    }

    /** The fiscal year of today, else the latest one. */
    public function year(): ?object
    {
        return $this->db->selectOne(
            'SELECT * FROM acc.fiscal_year WHERE company_id = ? ORDER BY CASE WHEN ? BETWEEN start_date AND end_date THEN 0 ELSE 1 END, start_date DESC LIMIT 1',
            [$this->id(), now()->toDateString()]);
    }

    // --- posting ----------------------------------------------------------------------------------------------

    /**
     * Post an event and return its voucher. A repeated post returns the first voucher.
     */
    public function post(array $event, string $maker, ?string $approver = null): object
    {
        $version = ['GEN.RECEIPT' => 1, 'GEN.PAYMENT' => 1, 'FUND.TRANSFER' => 1, 'PAY.SALARY_CASH' => 1, 'PAY.ACCRUE' => 1, 'PAY.PAYMENT' => 1, 'BILL.DEMAND' => 2, 'BILL.WAIVER' => 2][$event['event']] ?? null;
        if ($version !== null && ! $this->table('posting_rule')->where('event_type_code', $event['event'])->where('version', '>=', $version)->exists()) {
            (new RuleLoader($this->db))->loadFolder(HisabServiceProvider::SPEC.'/packs/nonprofit/posting_rules', $this->id(), 'nonprofit');
        }
        try {
            return $this->ledger->postEvent($this->id(), $event, $maker, $approver === $maker ? null : $approver);
        } catch (LedgerException $e) {
            if ($e->errorCode === LedgerException::DUPLICATE_EVENT && ($e->context['voucher'] ?? null) !== null) {
                return $e->context['voucher'];
            }
            throw $e;
        }
    }

    /** Refuses the maker as approver, unless the company allows it. */
    public function assertSecondPerson(string $maker, string $actor): void
    {
        if ($maker === $actor && ! $this->setting('self_approval')) {
            throw new InvalidArgumentException(__('Another user must approve this.'));
        }
    }

    /** An amount from a form, rounded to the currency. Takes commas and Bangla digits. */
    public function amount(?string $value, bool $zero = false): string
    {
        $value = str_replace([',', ' '], '', Format::latin((string) $value));
        if (! preg_match('/^\d{1,13}(\.\d{1,4})?$/', $value) && ! ($zero && $value === '')) {
            throw new InvalidArgumentException(__('Write the amount as a number, such as 1500.50.'));
        }
        $amount = Money::round(Money::of($value), (int) $this->company()->minor_units);
        if (! $zero && ! $amount->isPositive()) {
            throw new InvalidArgumentException(__('The amount must be more than zero.'));
        }

        return Money::db($amount);
    }

    public static function sum(iterable $values): BigDecimal
    {
        $sum = BigDecimal::zero();
        foreach ($values as $value) {
            $sum = $sum->plus(Money::of($value));
        }

        return $sum;
    }

    /** What went wrong, for the user. */
    public static function explain(Throwable $e): string
    {
        $text = ! $e instanceof LedgerException ? null : ([
            'PERIOD_LOCKED' => 'The month of this date is closed.',
            'NO_PERIOD' => 'No fiscal year covers this date.',
            'FUND_REQUIRED' => 'Choose a fund.',
            'FUND_RESTRICTED' => 'This fund may not be used for this ledger.',
            'COST_CENTRE_REQUIRED' => 'Choose a cost centre.',
            'PARTY_REQUIRED' => 'Choose a party of the right type.',
            'INACTIVE_ACCOUNT' => 'A ledger of this entry is switched off.',
            'SELF_APPROVAL' => 'Another user must approve this.',
            'ALREADY_REVERSED' => 'This is reversed already.',
            'OPENING_RULE' => 'Opening balances can be entered once, in the first fiscal year.',
        ][$e->errorCode] ?? null);

        return $text === null ? $e->getMessage() : __($text);
    }
}
