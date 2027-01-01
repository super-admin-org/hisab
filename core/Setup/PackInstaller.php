<?php

namespace OpenHisab\Setup;

use Illuminate\Database\ConnectionInterface;
use OpenHisab\Support\Db;
use RuntimeException;
use Symfony\Component\Yaml\Yaml;

/**
 * Installs the accounting part of packs (spec/packs, docs/07) into one company: chart packs from the spec seed,
 * then each pack's accounts, deactivations, renames, fund rules, funds, party types and posting rules, in the
 * order given (country, sector, organisation type). Runs in the company's context.
 *
 * Global parts of packs (statement lines, event types) are loaded by ChartInstaller::installReference().
 */
final class PackInstaller
{
    private Db $db;

    public function __construct(
        ConnectionInterface|Db $db,
        private string $specPath,
        private ChartInstaller $chart,
        private RuleLoader $rules,
    ) {
        $this->db = Db::on($db);
    }

    /** @param  list<string>  $packs */
    public function install(int $companyId, array $packs): void
    {
        $definitions = array_map(fn (string $code) => [$code, $this->definition($code)], $packs);

        $this->db->transaction(function () use ($companyId, $definitions) {
            $chartPacks = array_values(array_unique(array_merge(...array_map(fn ($d) => $d[1]['chart_packs'] ?? [], $definitions))));
            $this->chart->installChart($companyId, $chartPacks);

            foreach ($definitions as [$code, $pack]) {
                $dir = $this->specPath.'/packs/'.$code;
                // Switch off replaced ledgers first, so the pack's own ledgers can take their names.
                foreach ($pack['deactivate'] ?? [] as $account) {
                    $this->deactivate($companyId, (string) $account);
                }
                foreach ($pack['rename'] ?? [] as $account => $name) {
                    $this->rename($companyId, (string) $account, $name);
                }
                if (isset($pack['accounts'])) {
                    $this->upsertAccounts($companyId, $this->chart->csv('packs/'.$code.'/'.$pack['accounts']));
                }
                if (isset($pack['fund_rule_required'])) {
                    $this->db->table('account')->where('company_id', $companyId)->where('is_group', false)
                        ->where(fn ($q) => $q->whereIn('class', $pack['fund_rule_required']['classes'] ?? [])
                            ->orWhereIn('sub_type', $pack['fund_rule_required']['sub_types'] ?? []))
                        ->update(['fund_rule' => 'REQUIRED']);
                }
                if (isset($pack['party_types'])) {
                    $this->chart->addPartyTypes($companyId, Yaml::parseFile($dir.'/'.$pack['party_types']));
                }
                if (isset($pack['funds'])) {
                    $this->addFunds($companyId, Yaml::parseFile($dir.'/'.$pack['funds']));
                }
                if (isset($pack['posting_rules'])) {
                    $this->rules->loadFolder($dir.'/'.$pack['posting_rules'], $companyId, $code);
                }
            }
        });
    }

    /** @return array<string, mixed> */
    public function definition(string $code): array
    {
        $file = $this->specPath.'/packs/'.$code.'/pack.yaml';
        if (! is_file($file)) {
            throw new RuntimeException("Pack {$code} not found.");
        }

        return Yaml::parseFile($file);
    }

    /**
     * New codes are inserted; existing codes get their non-empty columns. Parents are set after all inserts.
     *
     * @param  list<array<string, string>>  $rows
     */
    private function upsertAccounts(int $companyId, array $rows): void
    {
        $columns = ['name', 'is_group', 'class', 'normal_side', 'sub_type', 'is_control', 'party_type', 'fs_line_code',
            'cf_code', 'cost_centre_rule', 'fund_rule', 'allow_manual'];

        $flag = fn (string $value) => $value === '' ? '' : $value === 'true';

        foreach ($rows as $r) {
            $values = [
                'name' => $r['name'], 'is_group' => $r['kind'] === '' ? '' : $r['kind'] === 'G',
                'class' => $r['class'], 'normal_side' => $r['normal_side'], 'sub_type' => $r['sub_type'],
                'is_control' => $flag($r['is_control']), 'party_type' => $r['party_type'], 'fs_line_code' => $r['fs_line_code'],
                'cf_code' => $r['cf_code'], 'cost_centre_rule' => $r['cost_centre_rule'], 'fund_rule' => $r['fund_rule'],
                'allow_manual' => $flag($r['allow_manual']),
            ];
            $set = array_filter($values, fn ($v) => $v !== '');
            if (isset($set['name'])) {
                $this->freeName($companyId, $set['name'], $r['code']);
            }

            $existing = $this->db->selectOne('SELECT id FROM acc.account WHERE company_id = ? AND code = ?', [$companyId, $r['code']]);
            if ($existing !== null) {
                if ($set !== []) {
                    $this->db->update('UPDATE acc.account SET '.implode(', ', array_map(fn ($c) => "{$c} = ?", array_keys($set))).' WHERE id = ?',
                        [...array_values($set), $existing->id]);
                }

                continue;
            }

            $set += ['is_control' => false, 'cost_centre_rule' => 'OPTIONAL', 'fund_rule' => 'NONE', 'allow_manual' => true];
            $set = array_intersect_key($set, array_flip($columns));
            $this->db->insert('INSERT INTO acc.account (company_id, code, '.implode(', ', array_keys($set)).') VALUES (?, ?'.str_repeat(', ?', count($set)).')',
                [$companyId, $r['code'], ...array_values($set)]);
        }

        foreach ($rows as $r) {
            if ($r['parent_code'] !== '') {
                $this->db->update(
                    'UPDATE acc.account SET parent_id = (SELECT id FROM acc.account WHERE company_id = ? AND code = ?) WHERE company_id = ? AND code = ?',
                    [$companyId, $r['parent_code'], $companyId, $r['code']]);
            }
        }
    }

    /** Account names are unique per company: an inactive account holding the name gives it up (docs/01 H1 style). */
    private function freeName(int $companyId, string $name, string $forCode): void
    {
        $holder = $this->db->selectOne('SELECT id, code, is_active FROM acc.account WHERE company_id = ? AND name = ? AND code <> ?', [$companyId, $name, $forCode]);
        if ($holder === null) {
            return;
        }
        if ($holder->is_active) {
            throw new RuntimeException("Account name '{$name}' for {$forCode} is already used by active account {$holder->code}.");
        }
        $this->db->update('UPDATE acc.account SET name = ? WHERE id = ?', ["{$name} ({$holder->code})", $holder->id]);
    }

    private function deactivate(int $companyId, string $code): void
    {
        $accounts = fn () => $this->db->table('account')->where('company_id', $companyId);
        for ($ids = $accounts()->where('code', $code)->pluck('id'); $ids->isNotEmpty(); $ids = $accounts()->whereIn('parent_id', $ids)->pluck('id')) {
            $accounts()->whereIn('id', $ids)->update(['is_active' => false]);
        }
    }

    private function rename(int $companyId, string $code, string $name): void
    {
        $this->freeName($companyId, $name, $code);
        $this->db->update('UPDATE acc.account SET name = ? WHERE company_id = ? AND code = ?', [$name, $companyId, $code]);
    }

    /** @param  list<array<string, mixed>>  $funds */
    private function addFunds(int $companyId, array $funds): void
    {
        foreach ($funds as $f) {
            $balance = $this->db->selectOne('SELECT id FROM acc.account WHERE company_id = ? AND code = ?', [$companyId, (string) $f['balance_account']])
                ?? throw new RuntimeException("Fund {$f['code']}: balance ledger {$f['balance_account']} not found.");
            $id = $this->db->selectOne('SELECT id FROM acc.fund WHERE company_id = ? AND code = ?', [$companyId, $f['code']])?->id
                ?? $this->db->insertGetId('fund', [
                    'company_id' => $companyId, 'code' => $f['code'], 'name' => $f['name'], 'restriction' => $f['restriction'],
                    'balance_account_id' => $balance->id, 'is_default' => (bool) ($f['default'] ?? false),
                ]);

            foreach ($f['accounts'] ?? [] as $code) {
                $account = $this->db->selectOne('SELECT id FROM acc.account WHERE company_id = ? AND code = ?', [$companyId, (string) $code]);
                if ($account !== null) {
                    $this->db->insertMissing('fund_account_rule', ['fund_id' => $id, 'account_id' => $account->id]);
                }
            }
        }
    }
}
