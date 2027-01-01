<?php

namespace OpenHisab\Setup;

use DateTimeInterface;
use Illuminate\Database\ConnectionInterface;
use OpenHisab\Support\Db;
use RuntimeException;
use Symfony\Component\Yaml\Yaml;

/**
 * Reads posting-rule YAML (spec §8.2 with docs/04 P3 and P4) and stores it as posting_rule and posting_rule_line
 * rows. A rule already stored with the same event, version and owner is left alone, so loading is idempotent;
 * a changed rule needs a new version.
 */
final class RuleLoader
{
    /** YAML key => posting_rule_line column */
    private const LINE_KEYS = [
        'account' => 'account_ref', 'amount' => 'amount_expr', 'party' => 'party_ref', 'costCentre' => 'cost_centre_ref',
        'billRef' => 'bill_ref', 'when' => 'condition_expr', 'narration' => 'narration_tpl', 'forEach' => 'for_each',
        'fund' => 'fund_ref', 'instrument' => 'instrument_ref', 'dueDate' => 'due_date_ref',
    ];

    private Db $db;

    public function __construct(ConnectionInterface|Db $db)
    {
        $this->db = Db::on($db);
    }

    /**
     * Load every *.yaml file of a folder. $companyId null stores global default rules (schema owner only).
     *
     * @return int rules added
     */
    public function loadFolder(string $folder, ?int $companyId, string $source): int
    {
        $added = 0;
        foreach (glob(rtrim($folder, '/\\').'/*.yaml') ?: [] as $file) {
            $added += (int) $this->store(self::parse(file_get_contents($file), basename($file)), $companyId, $source.'/'.basename($file));
        }

        return $added;
    }

    /**
     * Validate a rule definition and normalise it.
     *
     * @return array{event: string, version: int, effectiveFrom: string, effectiveTo: ?string, voucherType: array{default: string, cash: ?string, bank: ?string}, lines: list<array<string, mixed>>}
     */
    public static function parse(string $yaml, string $name = 'rule'): array
    {
        $rule = Yaml::parse($yaml, Yaml::PARSE_DATETIME);
        foreach (['event', 'voucherType', 'version', 'effectiveFrom', 'lines'] as $key) {
            if (! isset($rule[$key])) {
                throw new RuntimeException("{$name}: '{$key}' is missing.");
            }
        }

        $type = is_array($rule['voucherType'])
            ? ['default' => $rule['voucherType']['default'] ?? throw new RuntimeException("{$name}: voucherType.default is missing."),
                'cash' => $rule['voucherType']['cash'] ?? null, 'bank' => $rule['voucherType']['bank'] ?? null]
            : ['default' => (string) $rule['voucherType'], 'cash' => null, 'bank' => null];

        $lines = [];
        foreach (array_values($rule['lines']) as $i => $line) {
            $n = $i + 1;
            if (! in_array($line['side'] ?? null, ['D', 'C'], true) || empty($line['account']) || ! isset($line['amount'])) {
                throw new RuntimeException("{$name}: line {$n} needs side D or C, account and amount.");
            }
            if ($unknown = array_diff(array_keys($line), ['side', 'taxTag', ...array_keys(self::LINE_KEYS)])) {
                throw new RuntimeException("{$name}: line {$n} has unknown keys: ".implode(', ', $unknown));
            }
            $row = ['seq' => $n, 'side' => $line['side'], 'tax_tag' => (bool) ($line['taxTag'] ?? false)];
            foreach (self::LINE_KEYS as $key => $column) {
                $row[$column] = isset($line[$key]) ? (string) $line[$key] : null;
            }
            $lines[] = $row;
        }

        return [
            'event' => (string) $rule['event'],
            'version' => (int) $rule['version'],
            'effectiveFrom' => self::date($rule['effectiveFrom']),
            'effectiveTo' => isset($rule['effectiveTo']) ? self::date($rule['effectiveTo']) : null,
            'voucherType' => $type,
            'lines' => $lines,
        ];
    }

    /** @param  array<string, mixed>  $rule  from parse() */
    public function store(array $rule, ?int $companyId, string $source, string $status = 'ACTIVE'): bool
    {
        return $this->db->transaction(function () use ($rule, $companyId, $source, $status) {
            $exists = $this->db->selectOne(
                'SELECT id FROM acc.posting_rule WHERE COALESCE(company_id, 0) = ? AND event_type_code = ? AND version = ?',
                [$companyId ?? 0, $rule['event'], $rule['version']]);
            if ($exists !== null) {
                return false;
            }

            $id = $this->db->insertGetId('posting_rule', [
                'company_id' => $companyId, 'event_type_code' => $rule['event'], 'voucher_type_code' => $rule['voucherType']['default'],
                'voucher_type_cash' => $rule['voucherType']['cash'], 'voucher_type_bank' => $rule['voucherType']['bank'],
                'version' => $rule['version'], 'effective_from' => $rule['effectiveFrom'], 'effective_to' => $rule['effectiveTo'],
                'status' => $status, 'source' => $source,
            ]);

            foreach ($rule['lines'] as $line) {
                $columns = array_keys($line);
                $this->db->insert(
                    'INSERT INTO acc.posting_rule_line (rule_id, '.implode(', ', $columns).') VALUES (?'.str_repeat(', ?', count($columns)).')',
                    [$id, ...array_values($line)]);
            }

            return true;
        });
    }

    private static function date(mixed $value): string
    {
        return $value instanceof DateTimeInterface ? $value->format('Y-m-d') : (string) $value;
    }
}
