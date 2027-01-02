<?php

namespace SuperAdmin\Admin\Hisab\Tests;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use OpenHisab\Data\VoucherDraft;
use OpenHisab\Data\VoucherLine;
use OpenHisab\Ledger;
use OpenHisab\LedgerException;
use SuperAdmin\Admin\Hisab\CurrentCompany;
use SuperAdmin\Admin\Hisab\Manuals;
use SuperAdmin\Admin\Hisab\Reports;

class StandaloneTest extends TestCase
{
    private const CASH = '120501';

    private const BANK = '120511';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2026, 9, 1));
    }

    private function allow(): void
    {
        Gate::define('hisab', fn () => true);
    }

    private function transfer(array $more = []): array
    {
        return $this->voucher([['account' => self::CASH, 'debit' => '1,500.50'], ['account' => self::BANK, 'credit' => '1500.50'], ['account' => null]], $more);
    }

    public function test_the_screens_are_closed_without_the_gate(): void
    {
        $this->company();
        $this->actingAs($this->user(1))->get('/hisab/vouchers')->assertForbidden();
    }

    public function test_every_screen_opens(): void
    {
        $this->allow();
        $this->actingAs($this->user(1));
        $this->get('/hisab/vouchers')->assertOk()->assertSee('hisab:company');
        $this->company();
        foreach (self::PAGES as $page => $text) {
            $this->get('/hisab/'.$page)->assertOk()->assertSee($text)->assertSee('<title>', false)->assertSee('How to use this page');
        }
        $this->get('/hisab/reports/trial-balance?from=1999-01-01&to=1999-12-31')->assertOk()->assertSee('No fiscal year covers this date.');
    }

    public function test_the_manual_is_bilingual_and_shows_only_steps_of_the_page(): void
    {
        $this->allow();
        $this->company();
        $this->actingAs($this->user(1));
        $this->get('/hisab/reports/day-book')->assertSee('Every posted line')->assertDontSee('Choose the ledger to read');
        app()->setLocale('bn');
        $this->get('/hisab/reports/ledger')->assertSee('এই পেজটি কীভাবে ব্যবহার করবেন')->assertSee('যে লেজার দেখতে চান');

        // Every step points at a part that some view has, and every text has both languages.
        $views = implode('', array_map('file_get_contents', glob(__DIR__.'/../resources/views/*.blade.php')));
        $views .= implode('', array_map(fn ($r) => 'data-manual="report-'.$r.'"', array_keys(Reports::ALL)));
        foreach (Manuals::all() as $page) {
            $this->assertCount(2, array_filter($page['intro']));
            foreach ($page['steps'] as $target => $texts) {
                $this->assertStringContainsString('data-manual="'.$target.'"', $views);
                $this->assertCount(2, array_filter($texts));
            }
        }
    }

    public function test_a_voucher_needs_a_second_person_then_posts_and_reverses(): void
    {
        $this->allow();
        $id = $this->company();
        $this->actingAs($this->user(1))->post('/hisab/vouchers', $this->transfer())->assertRedirect()->assertSessionHasNoErrors();
        $entry = $this->t('journal_entry')->value('id');

        $this->get("/hisab/vouchers/{$entry}")->assertOk()->assertDontSee('Approve and post');
        $this->post("/hisab/vouchers/{$entry}/approve")->assertSessionHasErrors();
        $this->assertSame('SUBMITTED', $this->t('journal_entry')->value('status'));

        $this->actingAs($this->user(2))->post("/hisab/vouchers/{$entry}/approve")->assertSessionHasNoErrors();
        $this->get("/hisab/vouchers/{$entry}")->assertSee('JV/2627/00001')->assertSee('user:1')->assertSee('user:2');
        $this->get('/hisab/accounts')->assertSee('1,500.50');

        $this->post("/hisab/vouchers/{$entry}/reverse", ['date' => '2026-08-31', 'reason' => 'Wrong'])->assertSessionHasNoErrors();
        $reversal = $this->t('journal_entry')->max('id');
        $this->actingAs($this->user(1))->post("/hisab/vouchers/{$reversal}/approve")->assertSessionHasNoErrors();
        $this->get('/hisab/accounts')->assertDontSee('1,500.50');

        $this->artisan('hisab:check')->assertSuccessful();
        $this->books($id, function () {
            $this->t('journal_line')->where('id', $this->t('journal_line')->min('id'))->update(['debit' => 1]);
        });
        $this->artisan('hisab:check')->assertFailed();
    }

    public function test_bad_vouchers_are_refused_with_a_message(): void
    {
        $this->allow();
        $this->company();
        $this->actingAs($this->user(1));
        $bad = [
            $this->voucher([['account' => self::CASH, 'debit' => '10'], ['account' => self::BANK, 'credit' => '9']]),
            $this->voucher([['account' => self::CASH, 'debit' => 'ten'], ['account' => self::BANK, 'credit' => '10']]),
            $this->voucher([['account' => self::CASH, 'debit' => ','], ['account' => self::BANK, 'credit' => '10']]),
            $this->voucher([['account' => self::CASH, 'debit' => '-5'], ['account' => self::BANK, 'credit' => '-5']]),
            $this->voucher([['account' => self::CASH, 'debit' => '9999999999999999'], ['account' => self::BANK, 'credit' => '9999999999999999']]),
            $this->voucher([['debit' => '10'], ['account' => self::BANK, 'credit' => '10']]),
            $this->transfer(['type' => 'RV']),
            $this->transfer(['date' => '2030-01-01']),
        ];
        foreach ($bad as $i => $data) {
            $this->from('/hisab/vouchers/create')->post('/hisab/vouchers', $data)->assertRedirect('/hisab/vouchers/create')->assertSessionHasErrors();
            $this->assertSame(0, $this->t('journal_entry')->count(), "case {$i}");
        }
        $this->get('/hisab/vouchers/create')->assertOk();
    }

    public function test_a_locked_period_refuses_postings(): void
    {
        $this->allow();
        $this->company();
        $this->actingAs($this->user(1));
        $this->post('/hisab/years/2026-27/periods/2', ['level' => 'LOCKED'])->assertSessionHasNoErrors();
        $this->post('/hisab/vouchers', $this->transfer())->assertSessionHasErrors();
        $this->post('/hisab/years/2026-27/periods/2', ['level' => 'OPEN'])->assertSessionHasNoErrors();
        $this->post('/hisab/vouchers', $this->transfer())->assertSessionHasNoErrors();
    }

    public function test_years_open_once(): void
    {
        $this->allow();
        $this->company();
        $this->actingAs($this->user(1));
        $this->post('/hisab/years', ['code' => '2027-28', 'start_date' => '2027-07-01'])->assertSessionHasNoErrors();
        $this->post('/hisab/years', ['code' => '2027-28', 'start_date' => '2028-07-01'])->assertSessionHasErrors();
        $this->post('/hisab/years', ['code' => 'X', 'start_date' => '2027-09-01'])->assertSessionHasErrors();
        $this->assertSame(2, $this->t('fiscal_year')->count());
    }

    public function test_ledgers_can_be_added_renamed_and_switched_off(): void
    {
        $this->allow();
        $id = $this->company('ACME', ['--single-user' => true]);
        $this->actingAs($this->user(1));
        $this->post('/hisab/accounts', ['group' => '1205', 'code' => '120599', 'name' => 'Second till'])->assertSessionHasNoErrors();
        $this->post('/hisab/accounts', ['group' => '1205', 'code' => '120599', 'name' => 'Third till'])->assertSessionHasErrors();
        $this->put('/hisab/accounts/120599', ['name' => 'Shop till', 'is_active' => '1'])->assertSessionHasNoErrors();

        $this->post('/hisab/vouchers', $this->voucher([['account' => '120599', 'debit' => '5'], ['account' => self::CASH, 'credit' => '5']]))->assertSessionHasNoErrors();
        $this->post('/hisab/vouchers/'.$this->t('journal_entry')->value('id').'/approve')->assertSessionHasNoErrors();
        $this->put('/hisab/accounts/120599', ['name' => 'Shop till'])->assertSessionHasErrors();

        $this->assertSame([], $this->books($id, fn (Ledger $l) => array_filter($l->integrityChecks($id))));
    }

    public function test_companies_do_not_see_each_other(): void
    {
        $this->allow();
        $a = $this->company('A');
        $b = $this->company('B');
        $this->actingAs($this->user(1));
        CurrentCompany::resolveUsing(fn () => $a);
        $this->post('/hisab/vouchers', $this->transfer())->assertSessionHasNoErrors();
        $entry = $this->t('journal_entry')->value('id');

        CurrentCompany::resolveUsing(fn () => $b);
        $this->get("/hisab/vouchers/{$entry}")->assertNotFound();
        $this->actingAs($this->user(2))->post("/hisab/vouchers/{$entry}/approve")->assertNotFound();

        // No answer from the resolver opens no books at all.
        CurrentCompany::resolveUsing(fn () => null);
        $this->get('/hisab/vouchers')->assertSee('No company is chosen');
    }

    public function test_nonprofit_company(): void
    {
        $this->allow();
        $this->company('NGO', ['--nonprofit' => true, '--currency' => 'KWD', '--minor-units' => 3]);
        $this->actingAs($this->user(1))->get('/hisab/accounts')->assertOk();
        $this->assertEquals(3, $this->t('currency')->where('code', 'KWD')->value('minor_units'));
        $this->assertSame(0, $this->t('account')->where('code', '31')->where('is_active', true)->count());
        $this->assertGreaterThan(0, $this->t('account')->where('fund_rule', 'REQUIRED')->count());
    }

    public function test_events_post_once_per_key(): void
    {
        $id = $this->company();
        $this->books($id, function (Ledger $ledger) use ($id) {
            $event = ['event' => 'BANK.CONTRA', 'idempotencyKey' => 'k-a', 'date' => '2026-08-10', 'from' => self::BANK, 'to' => self::CASH, 'amount' => '0.10'];
            $first = $ledger->postEvent($id, $event, 'maker');
            $this->assertSame('CT/2627/00002', $ledger->postEvent($id, ['idempotencyKey' => 'K-A', 'amount' => '0.20'] + $event, 'maker')->number);
            try {
                $ledger->postEvent($id, $event, 'maker');
                $this->fail('The key was accepted twice.');
            } catch (LedgerException $e) {
                $this->assertSame(LedgerException::DUPLICATE_EVENT, $e->errorCode);
                $this->assertSame($first->number, $e->context['voucher']->number);
            }
            $this->assertSame('0.30', $ledger->ledger($id, self::CASH, '2026-07-01', '2027-06-30')['closing']);
            $this->assertSame([], array_filter($ledger->integrityChecks($id)));
        });
    }

    public function test_every_database_keeps_drafts_dates_and_bangla_texts_alike(): void
    {
        $id = $this->company();
        // Three bytes a letter: the text fills its column, counted in letters.
        $narration = str_repeat('ক', 500);
        $this->books($id, function (Ledger $ledger) use ($id, $narration) {
            $draft = fn (string $text) => $ledger->createDraft(new VoucherDraft($id, 'JV', '2026-08-10', $text,
                [new VoucherLine(self::CASH, '0.5', null), new VoucherLine(self::BANK, null, '0.5')]), 'maker');
            // Both wait without a number, which is not the same number twice.
            [$first, $second] = [$draft($narration), $draft('')];
            foreach ([$first, $second] as $entry) {
                $ledger->submit($entry, 'maker');
                $ledger->approve($entry, 'checker');
                $ledger->post($entry, 'checker');
            }
            $row = $this->t('journal_entry')->where('id', $first)->first();
            $this->assertSame([$narration, '2026-08-10'], [$row->narration, $row->voucher_date]);
            $this->assertSame([], array_filter($ledger->integrityChecks($id)));
        });
    }

    public function test_rollback_drops_only_its_own_tables(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Only PostgreSQL shares a schema with the application.');
        }
        $migration = require __DIR__.'/../database/migrations/2026_12_31_000100_create_hisab_tables.php';
        DB::statement("COMMENT ON SCHEMA acc IS 'someone else'");
        $migration->down();
        $migration->up();
        $this->assertNotNull(DB::selectOne("SELECT to_regclass('acc.journal_entry') AS found")->found);

        DB::statement("COMMENT ON SCHEMA acc IS 'super-admin-org/hisab'");
        $newer = require __DIR__.'/../database/migrations/2027_01_01_000100_create_hisab_daily_work_tables.php';
        $newest = require __DIR__.'/../database/migrations/2027_01_02_000100_create_hisab_due_voucher_and_layout_tables.php';
        $newer->up();
        $newest->up();
        $newest->down();
        $this->assertNull(DB::selectOne("SELECT to_regclass('acc.report_layout') AS found")->found);
        $newer->down();
        $this->assertNull(DB::selectOne("SELECT to_regclass('acc.entry') AS found")->found);
        $migration->down();
        $this->assertNull(DB::selectOne("SELECT to_regclass('acc.journal_entry') AS found")->found);
        $migration->up();
        $newer->up();
        $newest->up();
        $this->assertNotNull(DB::selectOne("SELECT to_regclass('acc.report_layout') AS found")->found);
        $this->assertNotNull(DB::selectOne("SELECT to_regclass('acc.entry') AS found")->found);
        $this->assertNotNull(DB::selectOne("SELECT to_regclass('acc.journal_entry') AS found")->found);
    }
}
