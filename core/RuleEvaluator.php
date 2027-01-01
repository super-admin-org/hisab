<?php

namespace OpenHisab;

use Brick\Math\BigDecimal;
use OpenHisab\Data\VoucherDraft;
use OpenHisab\Data\VoucherLine;
use OpenHisab\Support\Db;
use OpenHisab\Support\Money;

/**
 * Turns a business event into a voucher draft through its posting rule (spec §8, docs/04 P3 and P4). Pure apart
 * from reading rules and the chart: posting is PostingEngine's job, and a dry run uses this class alone.
 *
 * References: @event.<path>, @line.<path> and @item.<path> (the forEach item), @bank, @ledger:<code>,
 * @party.control, @party.advance, @fund(<ref>).balanceAccount, @tax.account (none until spec §6.6);
 * "a|b" takes the first that resolves. Amounts: names from event.amounts or the event, references, tax:<pattern>,
 * decimal literals, joined by + and -. Conditions: <operand> <op> <operand> with == != > >= < <=.
 * Lines whose amount is zero are dropped (docs/01 M5).
 */
final class RuleEvaluator
{
    public function __construct(private Db $db) {}

    /**
     * @param  array<string, mixed>  $event
     * @return array{draft: VoucherDraft, rule: object, eventType: object}
     */
    public function evaluate(int $companyId, array $event): array
    {
        $eventType = $this->eventType($event);
        $rule = $this->db->selectOne(
            "SELECT * FROM acc.posting_rule
             WHERE (company_id = ? OR company_id IS NULL) AND event_type_code = ? AND status = 'ACTIVE'
               AND effective_from <= ? AND (effective_to IS NULL OR effective_to >= ?)
             ORDER BY CASE WHEN company_id IS NULL THEN 1 ELSE 0 END, version DESC LIMIT 1",
            [$companyId, $eventType->code, $event['date'], $event['date']])
            ?? throw LedgerException::because(LedgerException::NO_POSTING_RULE, "{$eventType->code} on {$event['date']}");

        $lines = [];
        foreach ($this->db->select('SELECT * FROM acc.posting_rule_line WHERE rule_id = ? ORDER BY seq', [$rule->id]) as $spec) {
            $items = [null];
            if ($spec->for_each !== null) {
                $items = $this->value($companyId, $spec->for_each, $event, null);
                if (! is_array($items) || ! array_is_list($items)) {
                    $items = [];
                }
            }

            foreach ($items as $item) {
                $line = $this->line($companyId, $spec, $event, $item);
                if ($line !== null) {
                    $lines[] = $line;
                }
            }
        }

        $draft = new VoucherDraft(
            companyId: $companyId,
            voucherType: $this->voucherType($companyId, $rule, $event),
            date: (string) $event['date'],
            narration: mb_substr((string) ($event['narration'] ?? $eventType->description), 0, 500),
            lines: $lines,
            reference: isset($event['reference']) ? mb_substr((string) $event['reference'], 0, 60) : null,
            sourceModule: $eventType->module,
            sourceDocType: isset($event['sourceDocType']) ? (string) $event['sourceDocType'] : 'business_event',
            sourceDocId: (string) ($event['sourceDocId'] ?? $event['idempotencyKey'] ?? ''),
        );

        return ['draft' => $draft, 'rule' => $rule, 'eventType' => $eventType];
    }

    /** @param  array<string, mixed>  $event */
    public function eventType(array $event): object
    {
        foreach (['event', 'idempotencyKey', 'date'] as $key) {
            if (! isset($event[$key]) || ! is_scalar($event[$key]) || (string) $event[$key] === '') {
                throw LedgerException::because(LedgerException::INVALID_EVENT, "'{$key}' is missing");
            }
        }
        if (strlen((string) $event['idempotencyKey']) > 80) {
            throw LedgerException::because(LedgerException::INVALID_EVENT, 'idempotencyKey is longer than 80 characters');
        }
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $event['date']) || ! checkdate((int) substr($event['date'], 5, 2), (int) substr($event['date'], 8, 2), (int) substr($event['date'], 0, 4))) {
            throw LedgerException::because(LedgerException::INVALID_EVENT, "date {$event['date']} is not YYYY-MM-DD");
        }

        return $this->db->selectOne('SELECT * FROM acc.event_type WHERE code = ?', [(string) $event['event']])
            ?? throw LedgerException::because(LedgerException::NO_POSTING_RULE, "unknown event type {$event['event']}");
    }

    /** @param  array<string, mixed>  $event */
    private function line(int $companyId, object $spec, array $event, mixed $item): ?VoucherLine
    {
        if ($spec->condition_expr !== null && ! $this->condition($companyId, $spec->condition_expr, $event, $item)) {
            return null;
        }

        $amount = $this->amount($companyId, $spec->amount_expr, $event, $item);
        if ($amount->isZero()) {
            return null;
        }
        if ($amount->isNegative()) {
            throw LedgerException::because(LedgerException::RULE_INVALID, "line {$spec->seq}: amount {$spec->amount_expr} is negative ({$amount})");
        }

        $party = $this->string($this->value($companyId, $spec->party_ref, $event, $item));
        $account = $this->string($this->value($companyId, $spec->account_ref, $event, $item, $party))
            ?? throw LedgerException::because(LedgerException::RULE_INVALID, "line {$spec->seq}: account {$spec->account_ref} does not resolve");

        $instrument = $this->value($companyId, $spec->instrument_ref, $event, $item);
        if (is_string($instrument)) {
            $instrument = ['type' => $instrument];
        }

        $amount = (string) $amount;

        return new VoucherLine(
            account: $account,
            debit: $spec->side === 'D' ? $amount : null,
            credit: $spec->side === 'C' ? $amount : null,
            party: $party,
            costCentre: $this->string($this->value($companyId, $spec->cost_centre_ref, $event, $item)),
            fund: $this->string($this->value($companyId, $spec->fund_ref, $event, $item)),
            billRef: $this->string($this->value($companyId, $spec->bill_ref, $event, $item)),
            dueDate: $this->string($this->value($companyId, $spec->due_date_ref, $event, $item)),
            instrumentType: is_array($instrument) ? $this->string($instrument['type'] ?? null) : null,
            instrumentNo: is_array($instrument) ? $this->string($instrument['no'] ?? null) : null,
            instrumentDate: is_array($instrument) ? $this->string($instrument['date'] ?? null) : null,
            narration: ($n = $this->string($this->value($companyId, $spec->narration_tpl, $event, $item))) === null ? null : mb_substr($n, 0, 300),
        );
    }

    // --- references ---------------------------------------------------------------------------------------

    /** @param  array<string, mixed>  $event */
    private function value(int $companyId, ?string $ref, array $event, mixed $item, ?string $party = null): mixed
    {
        if ($ref === null || $ref === '') {
            return null;
        }
        foreach (explode('|', $ref) as $alternative) {
            $value = $this->single($companyId, trim($alternative), $event, $item, $party);
            if ($value !== null && $value !== '' && $value !== []) {
                return $value;
            }
        }

        return null;
    }

    /** @param  array<string, mixed>  $event */
    private function single(int $companyId, string $ref, array $event, mixed $item, ?string $party): mixed
    {
        if (! str_starts_with($ref, '@')) {
            return $ref;
        }
        if ($ref === '@bank') {
            return $event['bank'] ?? null;
        }
        if (str_starts_with($ref, '@ledger:')) {
            return substr($ref, 8);
        }
        if (str_starts_with($ref, '@event.')) {
            return self::dig($event, substr($ref, 7));
        }
        if (str_starts_with($ref, '@line.') || str_starts_with($ref, '@item.')) {
            return is_array($item) ? self::dig($item, substr($ref, 6)) : null;
        }
        if ($ref === '@event') {
            return $event;
        }
        if ($ref === '@party.control' || $ref === '@party.advance') {
            $column = $ref === '@party.control' ? 'control_account_id' : 'advance_account_id';
            $party ??= $this->string($event['party'] ?? null);

            return $party === null ? null : $this->db->selectOne(
                "SELECT a.code FROM acc.party p
                 JOIN acc.party_type t ON t.company_id = p.company_id AND t.code = p.party_type
                 JOIN acc.account a    ON a.id = t.{$column}
                 WHERE p.company_id = ? AND p.code = ?", [$companyId, $party])?->code;
        }
        if (preg_match('/^@fund\((.+)\)\.balanceAccount$/', $ref, $m)) {
            $fund = $this->string($this->single($companyId, $m[1], $event, $item, $party));

            return $fund === null ? null : $this->db->selectOne(
                'SELECT a.code FROM acc.fund f JOIN acc.account a ON a.id = f.balance_account_id WHERE f.company_id = ? AND f.code = ?',
                [$companyId, $fund])?->code;
        }
        if ($ref === '@tax.account') {
            return null;   // tax codes arrive with spec §6.6
        }

        throw LedgerException::because(LedgerException::RULE_INVALID, "unknown reference {$ref}");
    }

    /** @param  array<string, mixed>  $event */
    private function amount(int $companyId, string $expr, array $event, mixed $item): BigDecimal
    {
        $parts = preg_split('/\s*([+-])\s*/', trim($expr), -1, PREG_SPLIT_DELIM_CAPTURE);
        $total = BigDecimal::zero();
        $sign = '+';
        foreach ($parts as $part) {
            if ($part === '+' || $part === '-') {
                $sign = $part;

                continue;
            }
            if ($part === '') {
                continue;
            }
            $value = $this->term($companyId, $part, $event, $item);
            $total = $sign === '+' ? $total->plus($value) : $total->minus($value);
            $sign = '+';
        }

        return $total;
    }

    /** @param  array<string, mixed>  $event */
    private function term(int $companyId, string $term, array $event, mixed $item): BigDecimal
    {
        if (str_starts_with($term, 'tax:')) {
            $sum = BigDecimal::zero();
            foreach ((array) ($event['taxes'] ?? []) as $tax) {
                if (is_array($tax) && fnmatch(substr($term, 4), (string) ($tax['code'] ?? ''))) {
                    $sum = $sum->plus($this->decimal($tax['amount'] ?? null, $term));
                }
            }

            return $sum;
        }
        if (is_numeric($term)) {
            return BigDecimal::of($term);
        }
        $value = str_starts_with($term, '@')
            ? $this->value($companyId, $term, $event, $item)
            : ($event['amounts'][$term] ?? $event[$term] ?? null);

        return $this->decimal($value, $term);
    }

    /** @param  array<string, mixed>  $event */
    private function condition(int $companyId, string $expr, array $event, mixed $item): bool
    {
        if (! preg_match('/^\s*(.+?)\s*(==|!=|>=|<=|>|<)\s*(.+?)\s*$/', $expr, $m)) {
            $value = $this->operand($companyId, trim($expr), $event, $item);

            return $value instanceof BigDecimal ? ! $value->isZero() : ($value !== null && $value !== '' && $value !== false);
        }

        $left = $this->operand($companyId, $m[1], $event, $item);
        $right = $this->operand($companyId, $m[3], $event, $item);
        if (! $left instanceof BigDecimal && is_numeric($left) && $right instanceof BigDecimal) {
            $left = BigDecimal::of($left);
        }
        if (! $right instanceof BigDecimal && is_numeric($right) && $left instanceof BigDecimal) {
            $right = BigDecimal::of($right);
        }
        $cmp = $left instanceof BigDecimal && $right instanceof BigDecimal
            ? $left->compareTo($right)
            : strcmp((string) $left, (string) $right);

        return match ($m[2]) {
            '==' => $cmp === 0, '!=' => $cmp !== 0, '>' => $cmp > 0, '>=' => $cmp >= 0, '<' => $cmp < 0, '<=' => $cmp <= 0,
        };
    }

    /** @param  array<string, mixed>  $event */
    private function operand(int $companyId, string $token, array $event, mixed $item): mixed
    {
        if (preg_match('/^([\'"])(.*)\1$/', $token, $m)) {
            return $m[2];
        }
        if (is_numeric($token)) {
            return BigDecimal::of($token);
        }
        if (str_starts_with($token, '@')) {
            $value = $this->value($companyId, $token, $event, $item);

            return is_scalar($value) ? (string) $value : $value;
        }

        return $this->term($companyId, $token, $event, $item);
    }

    // --- helpers ----------------------------------------------------------------------------------------------

    /** @param  array<string, mixed>  $event */
    private function voucherType(int $companyId, object $rule, array $event): string
    {
        if (($rule->voucher_type_cash !== null || $rule->voucher_type_bank !== null) && isset($event['bank'])) {
            $subType = $this->db->selectOne('SELECT sub_type FROM acc.account WHERE company_id = ? AND code = ?', [$companyId, (string) $event['bank']])?->sub_type;
            if ($subType === 'CASH' && $rule->voucher_type_cash !== null) {
                return $rule->voucher_type_cash;
            }
            if ($subType === 'BANK' && $rule->voucher_type_bank !== null) {
                return $rule->voucher_type_bank;
            }
        }

        return $rule->voucher_type_code;
    }

    private function decimal(mixed $value, string $what): BigDecimal
    {
        if ($value === null || $value === '') {
            return BigDecimal::zero();
        }
        if (! is_scalar($value) || ! is_numeric((string) $value)) {
            throw LedgerException::because(LedgerException::INVALID_EVENT, "{$what} is not a decimal amount");
        }

        return Money::of((string) $value);
    }

    private function string(mixed $value): ?string
    {
        return is_scalar($value) && (string) $value !== '' ? (string) $value : null;
    }

    /** @param  array<string, mixed>  $data */
    private static function dig(array $data, string $path): mixed
    {
        foreach (explode('.', $path) as $key) {
            if (! is_array($data) || ! array_key_exists($key, $data)) {
                return null;
            }
            $data = $data[$key];
        }

        return $data;
    }
}
