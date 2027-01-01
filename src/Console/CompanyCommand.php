<?php

namespace SuperAdmin\Admin\Hisab\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use OpenHisab\Ledger;
use OpenHisab\Setup\ChartInstaller;
use OpenHisab\Setup\PackInstaller;
use SuperAdmin\Admin\Hisab\Books;
use SuperAdmin\Admin\Hisab\CurrentCompany;
use SuperAdmin\Admin\Hisab\HisabServiceProvider;
use SuperAdmin\Admin\Hisab\Setup;

class CompanyCommand extends Command
{
    protected $signature = 'hisab:company
        {code : A short unique code, such as ACME}
        {name : The legal name}
        {--start= : First day of the first fiscal year, YYYY-MM-DD (default: 1 January of this year)}
        {--go-live= : Date the books start, when it is later than --start. Earlier months are locked}
        {--currency=BDT : Base currency}
        {--minor-units=2 : Decimal places of the currency, when it is new}
        {--country=BD : Two-letter country code}
        {--timezone= : Default: the timezone of the application}
        {--chart=* : Parts of the chart of accounts: C core, BD Bangladesh taxes, RE real estate (default: C)}
        {--nonprofit : Use the nonprofit chart with fund accounting}
        {--single-user : Let one person approve their own vouchers}';

    protected $description = 'Create a company with its chart of accounts and first fiscal year';

    public function handle(CurrentCompany $company, ChartInstaller $chart, PackInstaller $packs, Ledger $ledger): int
    {
        $db = HisabServiceProvider::db();
        $dates = [];
        foreach (['start' => now()->startOfYear()->toDateString(), 'go-live' => null] as $option => $default) {
            $dates[$option] = $this->option($option) ?? $default;
            if ($dates[$option] !== null && ! Carbon::hasFormat($dates[$option], 'Y-m-d')) {
                $this->error("--{$option} must be a date like 2026-07-01.");

                return self::INVALID;
            }
        }
        if (Carbon::parse($dates['start'])->day !== 1) {
            $this->error('--start must be the first day of a month.');

            return self::INVALID;
        }
        $parts = $this->option('chart') ?: ['C'];
        if (array_diff($parts, ['C', 'BD', 'RE']) !== [] || ! in_array('C', $parts, true)) {
            $this->error('--chart takes C, BD and RE, and always needs C.');

            return self::INVALID;
        }
        if ($this->option('nonprofit') && array_diff($parts, ['C']) !== []) {
            $this->error('--nonprofit has its own chart. Use it without --chart.');

            return self::INVALID;
        }
        $currency = strtoupper($this->option('currency'));
        $country = strtoupper($this->option('country'));
        if (! preg_match('/^[A-Z]{3}$/', $currency) || ! preg_match('/^[A-Z]{2}$/', $country) || ! preg_match('/^[0-4]$/', $this->option('minor-units'))) {
            $this->error('--currency takes three letters, --country two letters, --minor-units 0 to 4.');

            return self::INVALID;
        }

        $id = $db->transaction(function () use ($db, $company, $chart, $packs, $ledger, $dates, $parts, $currency, $country) {
            if (! $db->table('currency')->exists()) {
                $chart->installReference();
            }
            $db->insertMissing('currency', ['code' => $currency], ['name' => $currency, 'minor_units' => (int) $this->option('minor-units')]);

            $start = Carbon::parse($dates['start']);
            $nonprofit = (bool) $this->option('nonprofit');
            $row = [
                'code' => $this->argument('code'), 'legal_name' => $this->argument('name'),
                'entity_type' => $nonprofit ? 'NGO' : 'PRIVATE_LTD', 'country_code' => $country, 'localization' => $country,
                'base_currency' => $currency, 'fy_start_month' => $start->month,
                'time_zone' => $this->option('timezone') ?? config('app.timezone'),
                'fund_accounting' => $nonprofit, 'go_live_date' => $dates['go-live'],
            ];
            // On PostgreSQL the id comes first: row-level security accepts the new row only inside its own company.
            $id = $db->isPostgres()
                ? (int) $db->selectOne("SELECT nextval('acc.company_id_seq') AS id")->id
                : $db->insertGetId('company', $row);
            $company->run($id, function () use ($id, $row, $start, $nonprofit, $db, $chart, $packs, $ledger, $dates, $parts) {
                if ($db->isPostgres()) {
                    $db->table('company')->insert(['id' => $id] + $row);
                }
                $nonprofit ? $packs->install($id, ['nonprofit']) : $chart->installChart($id, $parts);
                if ($this->option('single-user')) {
                    $db->table('voucher_type')->where('company_id', $id)->update(['requires_approval' => false]);
                    app(Books::class)->saveSettings(['entry_approval' => 'TEMPLATE', 'self_approval' => true], 'console');
                }
                if ($nonprofit) {
                    app(Setup::class)->createFund('GEN', __('General fund'), 'UNRESTRICTED');
                }
                $end = $start->copy()->addYear()->subDay();
                $code = $start->year === $end->year ? (string) $start->year : $start->year.'-'.$end->format('y');
                $ledger->openFiscalYear($id, $code, $dates['start'], 'console');
            });

            return $id;
        });

        $this->info("Company {$id} created: {$this->argument('name')}.");

        return self::SUCCESS;
    }
}
