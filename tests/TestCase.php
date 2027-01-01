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
        'vouchers' => 'No vouchers yet.', 'vouchers/create' => 'Submit for approval', 'accounts' => 'Add ledger', 'years' => 'Open year',
        'reports/trial-balance' => 'debit is positive', 'reports/ledger' => 'Closing', 'reports/day-book' => 'Narration',
        'reports/receipts-payments' => 'Closing cash and bank',
    ];

    protected function getPackageProviders($app)
    {
        return [HisabServiceProvider::class];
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
        ]);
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
