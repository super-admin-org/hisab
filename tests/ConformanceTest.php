<?php

namespace SuperAdmin\Admin\Hisab\Tests;

use Illuminate\Support\Facades\DB;
use OpenHisab\Data\VoucherDraft;
use OpenHisab\Data\VoucherLine;
use OpenHisab\Ledger;
use OpenHisab\Setup\ChartInstaller;
use Symfony\Component\Yaml\Yaml;

/**
 * Posts the Demo Developers journal of the OpenHisab specification and compares the result with
 * the expected trial balance. On PostgreSQL it runs as role hisab_app, so under row-level security.
 */
class ConformanceTest extends TestCase
{
    public function test_the_fixture_gives_the_expected_trial_balance(): void
    {
        $dir = 'fixtures/demo-developers-fy2526';
        $files = new ChartInstaller(DB::connection(), __DIR__);
        $fixture = Yaml::parseFile(__DIR__."/{$dir}/company.yaml");
        $chart = app(ChartInstaller::class);
        $chart->installReference();
        $id = (int) $this->t('company')->insertGetId($fixture['company']);

        $this->books($id, function (Ledger $ledger) use ($id, $dir, $files, $fixture, $chart) {
            $postgres = DB::getDriverName() === 'pgsql';
            if ($postgres) {
                DB::statement('SET LOCAL ROLE hisab_app');
            }
            $chart->installChart($id, $fixture['chart_packs']);
            $chart->addCostCategories($id, $fixture['cost_categories']);
            $chart->addCostCentres($id, $fixture['cost_centres']);
            $chart->addParties($id, Yaml::parseFile(__DIR__."/{$dir}/parties.yaml"));
            $ledger->openFiscalYear($id, '2025-26', '2025-07-01', 'setup');

            $groups = collect($files->csv("{$dir}/journal.csv"))->groupBy('voucher_no')->sortBy(fn ($g, $no) => $g[0]['voucher_date'].$no);
            foreach ($groups as $number => $rows) {
                $h = array_map(fn ($v) => $v, $rows[0]);
                $lines = $rows->map(function (array $l) {
                    $l = array_map(fn ($v) => $v === '' ? null : $v, $l);

                    return new VoucherLine($l['account'], $l['debit'], $l['credit'], $l['party'], $l['cost_centre'], null, $l['bill_ref'],
                        $l['due_date'], $l['instrument_type'], $l['instrument_no'], null, $l['line_narration'], $l['tax_base']);
                })->all();
                $entry = $ledger->createDraft(new VoucherDraft($id, $h['voucher_type'], $h['voucher_date'], $h['narration'], $lines, sourceModule: $h['source_module']), 'maker');
                $ledger->submit($entry, 'maker');
                $ledger->approve($entry, 'checker');
                $this->assertSame($number, $ledger->post($entry, 'checker')->number);
            }

            $this->assertCount(27, $groups);
            $columns = array_flip(['code', 'opening', 'period_dr', 'period_cr', 'closing']);
            $pick = fn (array $rows) => array_map(fn ($r) => array_replace($columns, array_intersect_key($r, $columns)), $rows);
            $this->assertSame($pick($files->csv("{$dir}/expected/trial_balance.csv")), $pick($ledger->trialBalance($id, '2025-07-01', '2026-06-30')));
            $this->assertSame([], array_filter($ledger->integrityChecks($id)));

            // A changed line breaks the hash chain.
            $line = $this->t('journal_line')->orderBy('id')->value('id');
            $this->t('journal_line')->where('id', $line)->increment('debit');
            $this->assertNotSame([], $ledger->integrityChecks($id)['hash_chain']);
            if ($postgres) {
                DB::statement('RESET ROLE');
            }
        });
    }
}
