<?php

namespace SuperAdmin\Admin\Hisab\Tests;

use Illuminate\Database\Query\Builder;
use Illuminate\Foundation\Auth\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use OpenHisab\Ledger;
use Orchestra\Testbench\TestCase as Base;
use SuperAdmin\Admin\Hisab\CurrentCompany;
use SuperAdmin\Admin\Hisab\HisabServiceProvider;

abstract class TestCase extends Base
{
    use RefreshDatabase;

    /** Every screen with text that only it shows. Super-admin's "permission denied" page also answers 200. */
    protected const PAGES = [
        'overview' => 'Last six months', 'entries' => 'No entries yet.', 'entries/create' => 'What is it for?', 'approvals' => 'Nothing waits here.', 'dues' => 'No dues here.',
        'payroll' => 'No salary runs yet.', 'bank' => 'No reconciliations yet.', 'close' => 'Count the cash', 'budget' => 'This year has no budget.',
        'vouchers' => 'No vouchers yet.', 'vouchers/create' => 'Submit for approval', 'accounts' => 'Add ledger', 'years' => 'Open year',
        'opening' => 'What is missing on one side', 'import' => 'Columns of the first line', 'settings' => 'Rules for entries',
        'setup/parties' => 'Nothing here yet.', 'setup/cost-centres' => 'Group', 'setup/money-accounts' => 'Kept by', 'setup/funds' => 'This company does not keep funds.',
        'setup/heads' => 'Make a head for every', 'setup/report-heads' => 'Ledgers', 'setup/employees' => 'Designation', 'setup/pay-components' => 'Percent of',
        'setup/charge-heads' => 'Paid with this income head', 'setup/plans' => 'Amount each month', 'setup/custom-fields' => 'Choices, with commas',
        'reports/trial-balance' => 'debit is positive', 'reports/ledger' => 'Closing', 'reports/day-book' => 'Narration', 'reports/receipts-payments' => 'Closing cash and bank',
        'reports/monthly' => 'Closing cash and bank', 'reports/heads' => 'Receipts', 'reports/cash-bank' => 'Money in', 'reports/income-expense' => 'Surplus or deficit',
        'reports/position' => 'Surplus not yet closed', 'reports/funds' => 'This company does not keep funds.', 'reports/budget' => 'Budget of the year', 'reports/party' => 'Opening',
        'setup/layouts' => 'A usual monthly statement', 'reports/own' => 'Nobody has designed a report yet.',
        'reports/dues' => 'Due on', 'reports/receipts' => 'Received from', 'reports/audit' => 'Time (UTC)',
    ];

    protected function getPackageProviders($app)
    {
        // Testbench does not discover the driver for Oracle by itself.
        return env('DB_DRIVER') === 'oracle' ? ['Yajra\Oci8\Oci8ServiceProvider', HisabServiceProvider::class] : [HisabServiceProvider::class];
    }

    protected function defineEnvironment($app)
    {
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        $driver = env('DB_DRIVER');
        $app['config']->set('database.default', 'books');
        $app['config']->set('database.connections.books', [
            'driver' => $driver, 'host' => env('DB_HOST'), 'port' => env('DB_PORT') ?: null, 'database' => env('DB_DATABASE'),
            'username' => env('DB_USERNAME'), 'password' => env('DB_PASSWORD'), 'prefix' => env('DB_PREFIX', ''),
            'charset' => in_array($driver, ['mysql', 'mariadb'], true) ? 'utf8mb4' : 'utf8', 'search_path' => 'public',
            'foreign_key_constraints' => true, 'trust_server_certificate' => true,
        ] + ($driver === 'oracle' ? ['service_name' => env('DB_DATABASE'), 'server_version' => env('DB_SERVER_VERSION', '11g')] : []));
        $app['config']->set('hisab.super_admin', false);
        $app['config']->set('hisab.web.enabled', true);
    }

    protected function tearDown(): void
    {
        CurrentCompany::resolveUsing(null);
        parent::tearDown();
    }

    protected function company(string $code = 'ACME', array $options = []): int
    {
        $this->artisan('hisab:company', ['code' => $code, 'name' => "{$code} Ltd", '--start' => '2026-07-01'] + $options)->assertSuccessful();

        return (int) $this->t('company')->where('code', $code)->value('id');
    }

    /** A core table, by the name it has on this database. */
    protected function t(string $table): Builder
    {
        return HisabServiceProvider::db()->table($table);
    }

    protected function books(int $company, callable $callback): mixed
    {
        return app(CurrentCompany::class)->run($company, fn () => $callback(app(Ledger::class)));
    }

    protected function user(int $id): User
    {
        return (new User)->forceFill(['id' => $id]);
    }

    protected function voucher(array $lines, array $more = []): array
    {
        return $more + ['type' => 'JV', 'date' => '2026-08-10', 'narration' => 'Test', 'lines' => $lines];
    }
}
