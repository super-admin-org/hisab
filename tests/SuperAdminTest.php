<?php

namespace SuperAdmin\Admin\Hisab\Tests;

use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use SuperAdmin\Admin\Admin;
use SuperAdmin\Admin\AdminServiceProvider;
use SuperAdmin\Admin\Hisab\Screens;

/**
 * The same screens inside super-admin. Skipped when super-admin is not installed.
 */
class SuperAdminTest extends TestCase
{
    protected function setUp(): void
    {
        if (! class_exists(Admin::class)) {
            $this->markTestSkipped('super-admin is not installed.');
        }
        // Another test class may have migrated without the panel's tables.
        RefreshDatabaseState::$migrated = false;
        parent::setUp();
        $this->travelTo(now()->setDate(2026, 9, 1));
    }

    protected function getPackageProviders($app)
    {
        return [AdminServiceProvider::class, ...parent::getPackageProviders($app)];
    }

    protected function getPackageAliases($app)
    {
        return ['Admin' => \SuperAdmin\Admin\Facades\Admin::class];
    }

    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);
        $dir = dirname((new \ReflectionClass(Admin::class))->getFileName(), 2);
        $app['config']->set('admin', require $dir.'/config/admin.php');
        foreach (config('admin.auth.guards', []) as $name => $guard) {
            $app['config']->set("auth.guards.{$name}", $guard);
        }
        foreach (config('admin.auth.providers', []) as $name => $provider) {
            $app['config']->set("auth.providers.{$name}", $provider);
        }
        // What `php artisan admin:install` would create.
        $app['config']->set('admin.directory', __DIR__.'/fixtures/admin');
        $app['config']->set('admin.bootstrap', __DIR__.'/fixtures/admin/bootstrap.php');
        $app['config']->set('hisab.super_admin', true);
        // With the package's own migrations, before the test's transaction: MySQL ends a transaction at every DDL.
        $app->afterResolving('migrator', fn ($migrator) => $migrator->path($dir.'/database/migrations'));
    }

    /** A panel user, with only this extension's permission or with none. */
    private function adminUser(string $name, bool $permitted = true, string $permission = 'ext.hisab')
    {
        $user = config('admin.database.users_model')::create(['username' => $name, 'password' => bcrypt('x'), 'name' => $name]);
        if ($permitted) {
            $user->permissions()->attach(DB::table(config('admin.database.permissions_table'))->where('slug', $permission)->value('id'));
        }

        return $user;
    }

    private function import(): void
    {
        $this->company();
        $this->artisan('admin:import', ['extension' => 'hisab'])->assertSuccessful();
    }

    public function test_the_screens_work_inside_the_panel(): void
    {
        $this->import();
        $this->get('/admin/hisab/vouchers')->assertRedirect();
        $this->get('/hisab/vouchers')->assertNotFound();

        $this->actingAs($this->adminUser('maker'), 'admin');
        foreach (self::PAGES as $page => $text) {
            $this->get('/admin/hisab/'.$page)->assertOk()->assertSee($text);
            if (class_exists(\SuperAdmin\Admin\Manual\Manual::class)) {
                $this->get('/admin/hisab/'.$page)->assertSee('How to use this page')->assertSee('laravel/manual/hisab');
            }
        }
        $this->post('/admin/hisab/vouchers', $this->voucher([['account' => '120501', 'debit' => '7'], ['account' => '120511', 'credit' => '7']]))
            ->assertRedirect()->assertSessionHasNoErrors();
        $id = $this->t('journal_entry')->value('id');
        $this->post("/admin/hisab/vouchers/{$id}/approve")->assertSessionHasErrors();
        $this->assertSame('SUBMITTED', $this->t('journal_entry')->value('status'));

        $this->actingAs($this->adminUser('checker'), 'admin')->post("/admin/hisab/vouchers/{$id}/approve")->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('checker', $this->t('journal_entry')->value('approved_by'));
        $this->get("/admin/hisab/vouchers/{$id}")->assertSee('JV/2627/00001')->assertSee('Reversal date');
    }

    public function test_a_user_without_the_permission_is_refused(): void
    {
        $this->import();

        $this->actingAs($this->adminUser('guest', false), 'admin');
        $this->get('/admin/hisab/vouchers')->assertDontSee('No vouchers yet.');
        $this->post('/admin/hisab/vouchers', $this->voucher([['account' => '120501', 'debit' => '7'], ['account' => '120511', 'credit' => '7']]));
        $this->assertSame(0, $this->t('journal_entry')->count());
    }

    public function test_the_menu_has_every_screen_once_and_keeps_the_items_of_version_1_0(): void
    {
        $model = config('admin.database.menu_model');
        $root = $model::create(['parent_id' => 0, 'order' => 1, 'title' => 'Accounting', 'icon' => 'icon-book', 'uri' => 'hisab']);
        $old = $model::create(['parent_id' => $root->id, 'order' => 2, 'title' => 'Ledger', 'icon' => 'icon-book-open', 'uri' => 'hisab/reports/ledger']);
        $this->import();
        $this->artisan('admin:import', ['extension' => 'hisab'])->assertSuccessful();

        $groups = Screens::menu();
        $this->assertSame(1 + count($groups) + array_sum(array_map(fn ($g) => count($g['items']), $groups)), $model::where('uri', 'like', 'hisab%')->count());
        $this->assertSame('Reports', $model::find($model::find($old->id)->parent_id)->title);
        $this->assertSame(4, DB::table(config('admin.database.permissions_table'))->where('slug', 'like', 'ext.hisab%')->count());
    }

    public function test_the_smaller_permissions_open_only_their_part(): void
    {
        $this->import();
        $allowed = function (string $permission, array $open, array $closed) {
            $this->actingAs($this->adminUser(str_replace('.', '-', $permission), true, $permission), 'admin');
            foreach ($open as $page) {
                $this->get('/admin/hisab/'.$page)->assertOk()->assertSee(self::PAGES[$page])->assertSee('class="card hisab"', false);
            }
            foreach ($closed as $page) {
                // The page of the panel that refuses may still show the manual.
                $this->get('/admin/hisab/'.$page)->assertDontSee('class="card hisab"', false);
            }
        };
        $allowed('ext.hisab.entry', ['overview', 'entries', 'entries/create', 'vouchers/create', 'dues', 'close'], ['settings', 'accounts', 'setup/parties', 'reports/ledger']);
        $this->post('/admin/hisab/vouchers', $this->voucher([['account' => '120501', 'debit' => '7'], ['account' => '120511', 'credit' => '7']]));
        $id = $this->t('journal_entry')->value('id');
        $this->get("/admin/hisab/vouchers/{$id}")->assertSee('Another user must approve this voucher.');
        $this->post("/admin/hisab/vouchers/{$id}/cancel");
        $this->assertSame('SUBMITTED', $this->t('journal_entry')->value('status'));

        $allowed('ext.hisab.report', ['overview', 'reports/ledger', 'entries'], ['settings', 'setup/parties', 'approvals']);
        $this->post("/admin/hisab/vouchers/{$id}/approve");
        $this->assertSame('SUBMITTED', $this->t('journal_entry')->value('status'));

        $allowed('ext.hisab.approve', ['approvals', 'overview'], ['settings', 'accounts']);
        $this->post("/admin/hisab/vouchers/{$id}/approve")->assertSessionHasNoErrors();
        $this->assertSame('POSTED', $this->t('journal_entry')->value('status'));
    }
}
