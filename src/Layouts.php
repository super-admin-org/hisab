<?php

namespace SuperAdmin\Admin\Hisab;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use InvalidArgumentException;
use OpenHisab\Ledger;
use OpenHisab\LedgerException;
use OpenHisab\Support\Money;

/**
 * Reports that a company designs itself. A layout is a list of blocks: texts, any report of the package, receipts beside
 * payments, lines of its own with sums of ledgers, signatures and page breaks. Nothing in a layout is executed.
 */
final class Layouts
{
    public const BLOCKS = [
        'text' => 'Text', 'figures' => 'Lines of your own', 'sides' => 'Receipts beside payments', 'report' => 'A ready report', 'signatures' => 'Signatures', 'break' => 'New page',
    ];

    public const STYLES = ['NORMAL' => 'Normal', 'BOLD' => 'Bold', 'CENTRE' => 'In the middle', 'HEADING' => 'Heading'];

    /** What a line of its own shows. */
    public const FIGURES = [
        'MOVE' => 'Change in the period', 'OPENING' => 'Balance before the period', 'CLOSING' => 'Balance at the end', 'RECEIPTS' => 'Money received', 'PAYMENTS' => 'Money paid',
        'FORMULA' => 'Worked out from other lines', 'TITLE' => 'Only a title',
    ];

    public const PERIODS = ['THIS' => 'This period', 'BEFORE' => 'The period before', 'LAST_YEAR' => 'The same days last year', 'YEAR' => 'Since the start of the year'];

    /** What may stand in a text. Those with _words give the amount in words. */
    public const WORDS = [
        'company', 'address', 'phone', 'from', 'to', 'month', 'today', 'opening', 'receipts', 'payments', 'net', 'closing',
        'opening_words', 'receipts_words', 'payments_words', 'net_words', 'closing_words',
    ];

    private const MAX_BLOCKS = 40;

    /** @var array<string, array> figures of a period, kept while one document is made */
    private array $seen = [];

    public function __construct(private Books $books, private Ledger $ledger, private Reports $reports) {}

    // --- layouts ----------------------------------------------------------------------------------------------

    /** @return Collection<int, string> id => name */
    public function names(): Collection
    {
        return $this->books->table('report_layout')->orderBy('sort')->orderBy('name')->pluck('name', 'id');
    }

    public function find(int $id): ?object
    {
        $layout = $this->books->table('report_layout')->where('id', $id)->first();
        if ($layout !== null) {
            $layout->blocks = json_decode($layout->blocks, true);
        }

        return $layout;
    }

    /** A new layout: empty, or with the blocks of a usual monthly statement, or a copy. */
    public function create(string $name, string $from, string $actor): int
    {
        $copy = ctype_digit($from) ? $this->find((int) $from) ?? abort(404) : null;
        $blocks = $copy->blocks ?? ($from === 'statement' ? $this->statement() : []);

        return $this->books->write(function () use ($name, $copy, $blocks, $actor) {
            $id = $this->books->insert('report_layout', [
                'name' => $name, 'landscape' => (bool) ($copy->landscape ?? false), 'letterhead' => (bool) ($copy->letterhead ?? true), 'heading' => (bool) ($copy->heading ?? true),
                'blocks' => json_encode($blocks, JSON_UNESCAPED_UNICODE),
            ]);
            $this->books->audit('report_layout', $id, 'CREATE', null, ['name' => $name], $actor);

            return $id;
        });
    }

    public function save(int $id, array $row, string $actor): void
    {
        $this->books->write(function () use ($id, $row, $actor) {
            $old = $this->books->find('report_layout', $id);
            $row = array_intersect_key($row, array_flip(['name', 'landscape', 'letterhead', 'heading', 'sort']));
            $this->books->table('report_layout')->where('id', $id)->update($row);
            $this->books->audit('report_layout', $id, 'UPDATE', ['name' => $old->name], ['name' => $row['name']], $actor);
        });
    }

    public function delete(int $id, string $actor): void
    {
        $this->books->write(function () use ($id, $actor) {
            $old = $this->books->find('report_layout', $id);
            if ((int) $this->books->setting('statement_layout') === $id) {
                throw new InvalidArgumentException(__('The settings use this report as the statement to publish. Choose another there first.'));
            }
            $this->books->table('report_layout')->where('id', $id)->delete();
            $this->books->audit('report_layout', $id, 'DELETE', ['name' => $old->name], null, $actor);
        });
    }

    public function addBlock(int $id, string $type, string $actor): void
    {
        $this->change($id, $actor, function (array $blocks) use ($type) {
            if (count($blocks) >= self::MAX_BLOCKS) {
                throw new InvalidArgumentException(__('A report can have at most :count parts.', ['count' => self::MAX_BLOCKS]));
            }
            $blocks[] = ['id' => Str::lower(Str::random(8)), 'type' => $type] + [
                'text' => ['text' => '', 'style' => 'NORMAL'], 'figures' => ['title' => '', 'periods' => ['THIS'], 'lines' => []], 'sides' => ['title' => '', 'words' => false],
                'report' => ['title' => '', 'report' => 'receipts-payments', 'account' => null, 'party' => null, 'codes' => true, 'zero' => true],
                'signatures' => ['names' => (string) $this->books->setting('signatures')], 'break' => [],
            ][$type];

            return $blocks;
        });
    }

    /** Change one block: save what the form sent, move it, or take it out. */
    public function editBlock(int $id, string $block, string $action, array $data, string $actor): void
    {
        $this->change($id, $actor, function (array $blocks) use ($block, $action, $data) {
            $at = array_search($block, array_column($blocks, 'id'), true);
            if ($at === false) {
                abort(404);
            }
            if ($action === 'delete') {
                array_splice($blocks, $at, 1);
            } elseif ($action === 'save') {
                $blocks[$at] = ['id' => $block, 'type' => $blocks[$at]['type']] + $this->clean($blocks[$at]['type'], $data);
            } elseif (isset($blocks[$to = $at + ($action === 'up' ? -1 : 1)])) {
                [$blocks[$at], $blocks[$to]] = [$blocks[$to], $blocks[$at]];
            }

            return $blocks;
        });
    }

    private function change(int $id, string $actor, callable $do): void
    {
        $this->books->write(function () use ($id, $actor, $do) {
            $layout = $this->find($id) ?? abort(404);
            $this->books->table('report_layout')->where('id', $id)->update(['blocks' => json_encode(array_values($do($layout->blocks)), JSON_UNESCAPED_UNICODE)]);
            $this->books->audit('report_layout', $id, 'UPDATE', null, ['name' => $layout->name], $actor);
        });
    }

    /** The fields of a block as they are kept. Throws when something in them is wrong. */
    private function clean(string $type, array $data): array
    {
        $text = fn (string $key, int $max = 200) => mb_substr(trim((string) ($data[$key] ?? '')), 0, $max);
        $one = fn (string $key, array $of) => in_array($data[$key] ?? null, $of, true) ? $data[$key] : $of[0];
        switch ($type) {
            case 'text':
                preg_match_all('/\{(\w+)\}/', $text('text', 2000), $m);
                if (($unknown = array_diff($m[1], self::WORDS)) !== []) {
                    throw new InvalidArgumentException(__('There is no :word to fill in.', ['word' => '{'.reset($unknown).'}']));
                }

                return ['text' => $text('text', 2000), 'style' => $one('style', array_keys(self::STYLES))];
            case 'sides':
                return ['title' => $text('title'), 'words' => (bool) ($data['words'] ?? false)];
            case 'signatures':
                return ['names' => $text('names', 300)];
            case 'report':
                $report = $one('report', array_keys(Reports::ALL));
                $account = $text('account', 20);
                $party = (int) ($data['party'] ?? 0);
                if (in_array('account', Reports::ALL[$report], true) && ! $this->books->table('account')->where('code', $account)->where('is_group', false)->exists()) {
                    throw new InvalidArgumentException(__('Choose the ledger to read.'));
                }
                if (in_array('party', Reports::ALL[$report], true) && ! $this->books->table('party')->where('id', $party)->exists()) {
                    throw new InvalidArgumentException(__('Choose the party to read.'));
                }

                return ['title' => $text('title'), 'report' => $report, 'account' => $account ?: null, 'party' => $party ?: null, 'codes' => (bool) ($data['codes'] ?? false), 'zero' => (bool) ($data['zero'] ?? false)];
            case 'figures':
                $lines = [];
                foreach (array_slice((array) ($data['lines'] ?? []), 0, 100) as $line) {
                    $label = mb_substr(trim((string) ($line['label'] ?? '')), 0, 200);
                    if ($label === '') {
                        continue;
                    }
                    $what = isset(self::FIGURES[$line['what'] ?? '']) ? $line['what'] : 'MOVE';
                    $of = mb_substr(trim(Format::latin((string) ($line['of'] ?? ''))), 0, 300);
                    $n = count($lines) + 1;
                    if ($what === 'FORMULA') {
                        // Lines above this one have a value, so a try finds every mistake but a division by zero.
                        Formula::evaluate($of, array_fill_keys(array_map(fn ($i) => 'L'.$i, $n > 1 ? range(1, $n - 1) : []), '1'));
                    } elseif ($what !== 'TITLE') {
                        foreach ($codes = self::codes($of) as $code) {
                            if (! $this->books->table('account')->where('code', 'like', $code.'%')->exists()) {
                                throw new InvalidArgumentException(__('Line :line: no ledger begins with :code.', ['line' => $n, 'code' => $code]));
                            }
                        }
                        if ($codes === []) {
                            throw new InvalidArgumentException(__('Line :line: write the codes of the ledgers.', ['line' => $n]));
                        }
                    }
                    $lines[] = ['label' => $label, 'what' => $what, 'of' => $what === 'TITLE' ? '' : $of, 'bold' => (bool) ($line['bold'] ?? false)];
                }

                return ['title' => $text('title'), 'periods' => array_values(array_intersect(array_keys(self::PERIODS), (array) ($data['periods'] ?? []))) ?: ['THIS'], 'lines' => $lines];
            default:
                return [];
        }
    }

    /** "41, 4201" as a list. @return list<string> */
    private static function codes(string $text): array
    {
        $codes = preg_split('/[\s,]+/', $text, -1, PREG_SPLIT_NO_EMPTY);
        foreach ($codes as $code) {
            if (! preg_match('/^[A-Za-z0-9.-]{1,20}$/', $code)) {
                throw new InvalidArgumentException(__('":code" is not the code of a ledger.', ['code' => $code]));
            }
        }

        return $codes;
    }

    /** Where most societies want to start. */
    private function statement(): array
    {
        $id = fn () => Str::lower(Str::random(8));

        return [
            ['id' => $id(), 'type' => 'text', 'text' => __('Receipts and payments').', {month}', 'style' => 'CENTRE'],
            ['id' => $id(), 'type' => 'sides', 'title' => '', 'words' => true],
            ['id' => $id(), 'type' => 'text', 'text' => __('Opening cash and bank').": {opening}\n".__('Closing cash and bank').': {closing} ({closing_words})', 'style' => 'NORMAL'],
            ['id' => $id(), 'type' => 'signatures', 'names' => (string) $this->books->setting('signatures')],
        ];
    }

    // --- documents --------------------------------------------------------------------------------------------

    /**
     * A layout with its figures. Plain data, so the screen, the print, the files and a published statement are the same.
     *
     * @return array{name: string, landscape: bool, letterhead: bool, heading: bool, about: string, blocks: list<array<string, mixed>>}
     */
    public function document(object $layout, string $from, string $to): array
    {
        if ($from > $to) {
            throw new InvalidArgumentException(__('The first day is after the last day.'));
        }
        $this->seen = [];
        $blocks = [];
        foreach ($layout->blocks as $b) {
            $blocks[] = match ($b['type']) {
                'text' => ['type' => 'text', 'style' => $b['style'], 'text' => $this->fill($b['text'], $from, $to)],
                'figures' => ['type' => 'table', 'title' => $b['title'], 'table' => $this->figures($b, $from, $to)],
                'sides' => ['type' => 'table', 'title' => $b['title'], 'table' => $this->sides($b['words'], $from, $to)],
                'report' => ['type' => 'table', 'title' => $b['title'] !== '' ? $b['title'] : __(Reports::ALL[$b['report']][0]), 'table' => $this->report($b, $from, $to)],
                'signatures' => ['type' => 'signatures', 'names' => array_values(array_filter(array_map('trim', explode(',', $b['names']))))],
                default => ['type' => 'break'],
            };
        }

        return [
            'name' => $layout->name, 'landscape' => (bool) $layout->landscape, 'letterhead' => (bool) $layout->letterhead, 'heading' => (bool) $layout->heading,
            'about' => $from.' – '.$to, 'blocks' => $blocks,
        ];
    }

    /** The document as the parts of a file. @return list<string|array<string, mixed>> */
    public static function parts(array $document): array
    {
        $parts = [$document['name'], $document['about']];
        foreach ($document['blocks'] as $b) {
            if ($b['type'] === 'text') {
                array_push($parts, ...explode("\n", str_replace("\r", '', $b['text'])));
            } elseif (isset($b['table'])) {
                array_push($parts, ...array_filter([$b['title'], $b['table']]));
            }
        }

        return $parts;
    }

    private function fill(string $text, string $from, string $to): string
    {
        return preg_replace_callback('/\{(\w+)\}/', function (array $m) use ($from, $to) {
            $key = preg_replace('/_words$/', '', $m[1]);
            if (in_array($key, ['opening', 'receipts', 'payments', 'net', 'closing'], true)) {
                $amount = $this->cash($from, $to)['totals'][$key] ?? '0';

                return $key === $m[1] ? Format::money($amount) : Format::words($amount);
            }

            return match ($key) {
                'company' => $this->books->company()->legal_name,
                'address', 'phone' => (string) $this->books->setting($key),
                'from' => Format::digits($from),
                'to' => Format::digits($to),
                'today' => Format::digits(now()->toDateString()),
                'month' => Format::digits(Carbon::parse($to)->locale(app()->getLocale())->translatedFormat('F Y')),
                default => $m[0],
            };
        }, $text);
    }

    private function report(array $b, string $from, string $to): array
    {
        $chooses = Reports::ALL[$b['report']];
        $table = $this->reports->make($b['report'], ['to' => $to, 'account' => $b['account'], 'party' => $b['party']] + (in_array('date', $chooses, true) ? [] : ['from' => $from]));
        $numbers = array_keys(array_filter(array_column($table['columns'], 'num')));
        if (! $b['zero']) {
            $table['rows'] = array_values(array_filter($table['rows'], function ($row) use ($numbers) {
                $amounts = array_filter(array_map(fn ($i) => $row['cells'][$i] ?? '', $numbers), fn ($v) => $v !== '');

                return $row['bold'] || $amounts === [] || array_filter($amounts, fn ($v) => ! Money::of($v)->isZero()) !== [];
            }));
        }
        if (! $b['codes'] && $table['columns'][0]['label'] === __('Code')) {
            array_shift($table['columns']);
            $table['rows'] = array_map(function ($row) {
                array_shift($row['cells']);

                return $row;
            }, $table['rows']);
        }

        return $table;
    }

    /** Receipts on the left and payments on the right, under the heads of the statement. */
    private function sides(bool $words, string $from, string $to): array
    {
        $data = $this->cash($from, $to);
        $sides = [];
        foreach (['receipts', 'payments'] as $side) {
            $sides[$side] = array_map(fn ($r) => [$r['name'], $r['amount']], $this->reports->group($data[$side], $side));
        }
        $rows = [];
        for ($i = 0; $i < max(count($sides['receipts']), count($sides['payments'])); $i++) {
            $rows[] = ['cells' => array_merge($sides['receipts'][$i] ?? ['', ''], $sides['payments'][$i] ?? ['', '']), 'bold' => false];
        }
        $rows[] = ['cells' => [__('Total'), $data['totals']['receipts'], __('Total'), $data['totals']['payments']], 'bold' => true];
        if ($words) {
            $rows[] = ['cells' => [Format::words($data['totals']['receipts']), '', Format::words($data['totals']['payments']), ''], 'bold' => false];
        }
        $column = fn (string $label, bool $num) => ['label' => $label, 'num' => $num];

        return ['columns' => [$column(__('Receipts'), false), $column(__('Amount'), true), $column(__('Payments'), false), $column(__('Amount'), true)], 'rows' => $rows, 'note' => null];
    }

    private function figures(array $b, string $from, string $to): array
    {
        $columns = [['label' => '', 'num' => false]];
        $cells = [];
        foreach ($b['periods'] as $period) {
            [$start, $end] = $this->period($period, $from, $to);
            $columns[] = ['label' => count($b['periods']) === 1 ? __('Amount') : $start.' – '.$end, 'num' => true];
            $values = [];
            foreach ($b['lines'] as $i => $line) {
                if ($line['what'] === 'TITLE') {
                    $cells[$i][] = '';

                    continue;
                }
                $values['L'.($i + 1)] = $line['what'] === 'FORMULA' ? Formula::evaluate($line['of'], $values) : $this->figure($line['what'], self::codes($line['of']), $start, $end);
                $cells[$i][] = Money::out($values['L'.($i + 1)]);
            }
        }
        $rows = [];
        foreach ($b['lines'] as $i => $line) {
            $rows[] = ['cells' => [$line['label'], ...$cells[$i]], 'bold' => $line['bold']];
        }

        return ['columns' => $columns, 'rows' => $rows, 'note' => null];
    }

    /** The sum of all ledgers that begin with one of the codes. Each counts on its own side, so income is positive. */
    private function figure(string $what, array $codes, string $from, string $to)
    {
        $wanted = fn (array $r) => array_filter($codes, fn ($code) => str_starts_with((string) $r['code'], $code)) !== [];
        if ($what === 'RECEIPTS' || $what === 'PAYMENTS') {
            return Books::sum(array_column(array_filter($this->cash($from, $to)[strtolower($what)], $wanted), 'amount'));
        }
        $sum = Money::of('0');
        foreach (array_filter($this->balances($from, $to), $wanted) as $r) {
            $debit = match ($what) {
                'OPENING' => Money::of($r['opening']),
                'CLOSING' => Money::of($r['closing']),
                default => Money::of($r['period_dr'])->minus(Money::of($r['period_cr'])),
            };
            $sum = in_array($r['class'], ['ASSET', 'EXPENSE'], true) ? $sum->plus($debit) : $sum->minus($debit);
        }

        return $sum;
    }

    /** @return array{0: string, 1: string} */
    private function period(string $period, string $from, string $to): array
    {
        $start = Carbon::parse($from);
        $end = Carbon::parse($to);
        switch ($period) {
            case 'YEAR':
                return [$this->books->period($to)->year_start ?? $from, $to];
            case 'LAST_YEAR':
                $last = $end->copy()->subYearNoOverflow();

                // The end of February is the end of February in every year.
                return [$start->subYearNoOverflow()->toDateString(), ($end->isLastOfMonth() ? $last->endOfMonth() : $last)->toDateString()];
            case 'BEFORE':
                $before = $start->copy()->subDay();
                if ($start->day === 1 && $end->isLastOfMonth()) {
                    $months = ($end->year - $start->year) * 12 + $end->month - $start->month + 1;

                    return [$start->copy()->subMonthsNoOverflow($months)->toDateString(), $before->toDateString()];
                }

                return [$start->copy()->subDays((int) round(abs($start->diffInDays($end))) + 1)->toDateString(), $before->toDateString()];
            default:
                return [$from, $to];
        }
    }

    private function cash(string $from, string $to): array
    {
        return $this->seen["cash {$from} {$to}"] ??= $this->ledger->receiptsAndPayments($this->books->id(), $from, $to);
    }

    /** Nothing before the first fiscal year: a comparison with it shows zero. */
    private function balances(string $from, string $to): array
    {
        try {
            return $this->seen["balances {$from} {$to}"] ??= $this->ledger->trialBalance($this->books->id(), $from, $to);
        } catch (LedgerException $e) {
            if ($e->errorCode !== 'NO_PERIOD') {
                throw $e;
            }

            return [];
        }
    }
}
