<?php

namespace SuperAdmin\Admin\Hisab\Tests;

use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use SuperAdmin\Admin\Admin;
use SuperAdmin\Admin\AdminServiceProvider;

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
    private function adminUser(string $name, bool $permitted = true)
    {
        $user = config('admin.database.users_model')::create(['username' => $name, 'password' => bcrypt('x'), 'name' => $name]);
        if ($permitted) {
            $user->permissions()->attach(DB::table(config('admin.database.permissions_table'))->where('slug', 'ext.hisab')->value('id'));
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
        $this->assertSame(8, DB::table(config('admin.database.menu_table'))->where('uri', 'like', 'hisab%')->count());

        $this->actingAs($this->adminUser('guest', false), 'admin');
        $this->get('/admin/hisab/vouchers')->assertDontSee('No vouchers yet.');
        $this->post('/admin/hisab/vouchers', $this->voucher([['account' => '120501', 'debit' => '7'], ['account' => '120511', 'credit' => '7']]));
        $this->assertSame(0, $this->t('journal_entry')->count());
    }
}
