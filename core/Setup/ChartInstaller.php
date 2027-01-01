<?php

namespace OpenHisab\Setup;

use Illuminate\Database\ConnectionInterface;
use OpenHisab\Support\Db;
use RuntimeException;
use Symfony\Component\Yaml\Yaml;

/**
 * Loads the spec's seed data (spec/seed, spec §7): global reference data once, and per company the chart of
 * accounts from the chosen packs, the voucher types, cost centres and parties.
 *
 * Reference data (currencies, statement lines) has no company and no row-level security, so installReference()
 * runs as the schema owner (a seeder or migration). The per-company methods run in the company's context.
 */
final class ChartInstaller
{
    private Db $db;

    public function __construct(ConnectionInterface|Db $db, private string $specPath)
    {
        $this->db = Db::on($db);
    }

    /** The spec folder (SQL, seed data, packs, fixtures). */
    public function specPath(): string
    {
        return $this->specPath;
    }

    /**
     * Currencies, statement lines and event types from spec/seed and from every pack, and the spec's global
     * default posting rules (spec/seed/posting_rules). Idempotent.
     */
    public function installReference(): void
    {
        $this->db->transaction(function () {
            foreach ($this->csv('seed/currencies.csv') as $c) {
                $this->db->insertMissing('currency', ['code' => $c['code']], ['name' => $c['name'], 'minor_units' => (int) $c['minor_units']]);
            }

            $lines = $this->csv('seed/fs_lines.csv');
            $eventTypes = $this->csv('seed/event_types.csv');
            foreach (glob($this->specPath.'/packs/*/pack.yaml') ?: [] as $file) {
                $pack = Yaml::parseFile($file);
                $dir = 'packs/'.basename(dirname($file)).'/';
                if (isset($pack['fs_lines'])) {
                    $lines = [...$lines, ...$this->csv($dir.$pack['fs_lines'])];
                }
                if (isset($pack['event_types'])) {
                    $eventTypes = [...$eventTypes, ...Yaml::parseFile($this->specPath.'/'.$dir.$pack['event_types'])];
                }
            }

            foreach ($eventTypes as $t) {
                $this->db->insertMissing('event_type', ['code' => $t['code']], ['module' => $t['module'], 'description' => $t['description']]);
            }
            foreach ($lines as $l) {
                $this->db->insertMissing('fs_line', ['code' => $l['code']],
                    ['statement' => $l['statement'], 'name' => $l['name'], 'sort_order' => (int) $l['sort_order'], 'sign' => (int) $l['sign']]);
            }
            foreach ($lines as $l) {
                if ($l['parent_code'] !== '') {
                    $this->db->update('UPDATE acc.fs_line SET parent_code = ? WHERE code = ?', [$l['parent_code'], $l['code']]);
                }
            }

            (new RuleLoader($this->db))->loadFolder($this->specPath.'/seed/posting_rules', null, 'spec/seed');
        });
    }

    /**
     * Accounts of the given packs (C core, BD Bangladesh, RE real estate, NP nonprofit ...), then the voucher types.
     *
     * @param  list<string>  $packs
     */
    public function installChart(int $companyId, array $packs): void
    {
        $this->db->transaction(function () use ($companyId, $packs) {
            $accounts = array_filter($this->csv('seed/coa.csv'), fn ($a) => in_array($a['pack'], $packs, true));
            $ids = [];
            foreach ($accounts as $a) {
                $ids[$a['code']] = $this->db->insertGetId('account', [
                    'company_id' => $companyId, 'code' => $a['code'], 'name' => $a['name'], 'is_group' => $a['kind'] === 'G',
                    'class' => $a['class'], 'normal_side' => $a['normal_side'], 'sub_type' => $this->null($a['sub_type']),
                    'is_control' => $a['is_control'] === 'true', 'party_type' => $this->null($a['party_type']),
                    'fs_line_code' => $this->null($a['fs_line_code']), 'cf_code' => $this->null($a['cf_code']),
                    'cost_centre_rule' => $a['cost_centre_rule'], 'allow_manual' => $a['allow_manual'] === 'true',
                ]);
            }
            foreach ($accounts as $a) {
                if ($a['parent_code'] === '') {
                    continue;
                }
                $parent = $ids[$a['parent_code']] ?? throw new RuntimeException("Account {$a['code']}: parent {$a['parent_code']} is not in the chosen packs.");
                $this->db->update('UPDATE acc.account SET parent_id = ? WHERE id = ?', [$parent, $ids[$a['code']]]);
            }

            foreach ($this->csv('seed/voucher_types.csv') as $t) {
                $this->db->insert(
                    'INSERT INTO acc.voucher_type (company_id, code, name, nature, number_format, requires_approval) VALUES (?, ?, ?, ?, ?, ?)',
                    [$companyId, $t['code'], $t['name'], $t['nature'], $t['number_format'], $t['requires_approval'] === 'true']);
            }

            $this->addPartyTypes($companyId, $this->csv('seed/party_types.csv'));
        });
    }

    /**
     * Party types (docs/04 P1). An existing type gets the new name and ledgers. A ledger that is not in the
     * company's chart leaves its column empty.
     *
     * @param  list<array<string, mixed>>  $types  code, name, control_account, advance_account
     */
    public function addPartyTypes(int $companyId, array $types): void
    {
        $ledger = fn (mixed $code) => $code === null || $code === '' ? null
            : $this->db->selectOne('SELECT id FROM acc.account WHERE company_id = ? AND code = ? AND is_group = FALSE', [$companyId, (string) $code])?->id;

        foreach ($types as $t) {
            $this->db->table('party_type')->updateOrInsert(['company_id' => $companyId, 'code' => $t['code']], [
                'name' => $t['name'], 'control_account_id' => $ledger($t['control_account'] ?? null),
                'advance_account_id' => $ledger($t['advance_account'] ?? null),
            ]);
        }
    }

    /** @param  list<array{code: string, name: string}>  $categories */
    public function addCostCategories(int $companyId, array $categories): void
    {
        foreach ($categories as $c) {
            $this->db->insert('INSERT INTO acc.cost_category (company_id, code, name) VALUES (?, ?, ?)', [$companyId, $c['code'], $c['name']]);
        }
    }

    /** @param  list<array{code: string, name: string, category: string, parent?: string}>  $centres  parents first */
    public function addCostCentres(int $companyId, array $centres): void
    {
        foreach ($centres as $c) {
            $category = $this->idOf('acc.cost_category', $companyId, $c['category']);
            $parent = isset($c['parent']) ? $this->idOf('acc.cost_centre', $companyId, $c['parent']) : null;
            $this->db->insert('INSERT INTO acc.cost_centre (company_id, category_id, code, name, parent_id) VALUES (?, ?, ?, ?, ?)',
                [$companyId, $category, $c['code'], $c['name'], $parent]);
        }
    }

    /** @param  list<array<string, mixed>>  $parties */
    public function addParties(int $companyId, array $parties): void
    {
        foreach ($parties as $p) {
            $this->db->insert(
                'INSERT INTO acc.party (company_id, code, name, party_type, tin, bin, withholding_profile, payment_terms_days)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                [$companyId, $p['code'], $p['name'], $p['party_type'], $p['tin'] ?? null, $p['bin'] ?? null,
                    $p['withholding_profile'] ?? null, $p['payment_terms_days'] ?? null]);
        }
    }

    /** @return list<array<string, string>> */
    public function csv(string $relative): array
    {
        $handle = fopen($this->specPath.'/'.$relative, 'r') ?: throw new RuntimeException("Cannot read {$relative}");
        $header = fgetcsv($handle, escape: '');
        $rows = [];
        while (($row = fgetcsv($handle, escape: '')) !== false) {
            if ($row !== [null]) {
                $rows[] = array_combine($header, $row);
            }
        }
        fclose($handle);

        return $rows;
    }

    private function idOf(string $table, int $companyId, string $code): int
    {
        return (int) ($this->db->selectOne("SELECT id FROM {$table} WHERE company_id = ? AND code = ?", [$companyId, $code])?->id
            ?? throw new RuntimeException("{$table} {$code} not found"));
    }

    private function null(string $value): ?string
    {
        return $value === '' ? null : $value;
    }
}
