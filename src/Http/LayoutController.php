<?php

namespace SuperAdmin\Admin\Hisab\Http;

use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use InvalidArgumentException;
use OpenHisab\LedgerException;
use SuperAdmin\Admin\Hisab\Books;
use SuperAdmin\Admin\Hisab\Chart;
use SuperAdmin\Admin\Hisab\Layouts;
use SuperAdmin\Admin\Hisab\Reports;
use SuperAdmin\Admin\Hisab\Screens;

/** Reports that the company designs itself: the designer under the setup, and the reports under the reports. */
class LayoutController extends Controller
{
    public function __construct(protected Books $books, private Layouts $layouts) {}

    // --- the designer -----------------------------------------------------------------------------------------

    public function index()
    {
        return Screens::page(__('Report designer'), 'layouts', ['layouts' => $this->layouts->names()]);
    }

    public function store(Request $request)
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:150'], 'from' => ['required', 'string', 'regex:/^(statement|empty|\d{1,18})$/']]);

        return $this->attempt(fn () => $this->layouts->create($data['name'], $data['from'], Screens::actor()), fn (int $id) => [route('hisab.layouts.edit', $id), __('Saved.')]);
    }

    public function edit(Chart $chart, int $id)
    {
        $layout = $this->layouts->find($id) ?? abort(404);

        return Screens::page($layout->name, 'layout-edit', [
            'layout' => $layout, 'reports' => array_map(fn ($r) => __($r[0]), Reports::ALL), 'ledgers' => $chart->ledgers(), 'parties' => $this->books->parties(),
        ]);
    }

    public function update(Request $request, int $id)
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:150'], 'sort' => ['nullable', 'integer', 'between:0,9999']]);
        $row = ['name' => $data['name'], 'sort' => (int) ($data['sort'] ?? 100)];
        foreach (['landscape', 'letterhead', 'heading'] as $check) {
            $row[$check] = $request->boolean($check);
        }

        return $this->attempt(fn () => $this->layouts->save($id, $row, Screens::actor()), fn () => [route('hisab.layouts.edit', $id), __('Saved.')]);
    }

    public function destroy(int $id)
    {
        return $this->attempt(fn () => $this->layouts->delete($id, Screens::actor()), fn () => [route('hisab.layouts'), __('Deleted.')]);
    }

    public function add(Request $request, int $id)
    {
        $type = $request->validate(['type' => ['required', Rule::in(array_keys(Layouts::BLOCKS))]])['type'];

        return $this->attempt(fn () => $this->layouts->addBlock($id, $type, Screens::actor()), fn () => [route('hisab.layouts.edit', $id), __('Added. Fill it in and save it.')]);
    }

    public function block(Request $request, int $id, string $block)
    {
        $action = $request->validate(['action' => ['required', Rule::in(['save', 'up', 'down', 'delete'])]])['action'];
        $text = ['nullable', 'string', 'max:2000'];
        $data = $action !== 'save' ? [] : $request->validate([
            'text' => $text, 'style' => $text, 'title' => $text, 'names' => $text, 'words' => $text, 'report' => $text, 'account' => $text, 'party' => ['nullable', 'integer'], 'codes' => $text, 'zero' => $text,
            'periods' => ['nullable', 'array'], 'periods.*' => $text, 'lines' => ['nullable', 'array', 'max:105'], 'lines.*' => ['array'], 'lines.*.*' => $text,
        ]);

        return $this->attempt(fn () => $this->layouts->editBlock($id, $block, $action, $data, Screens::actor()),
            fn () => [route('hisab.layouts.edit', $id).($action === 'delete' ? '' : '#part-'.$block), __('Saved.')]);
    }

    // --- the reports ------------------------------------------------------------------------------------------

    public function own()
    {
        return Screens::page(__('Your own reports'), 'own-reports', ['layouts' => $this->layouts->names()]);
    }

    public function show(Request $request, int $id)
    {
        $layout = $this->layouts->find($id) ?? abort(404);
        $dates = $request->validate(['from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d']]);
        $from = $dates['from'] ?? now()->startOfMonth()->toDateString();
        $to = $dates['to'] ?? now()->endOfMonth()->toDateString();
        $document = $error = null;
        try {
            $document = $this->layouts->document($layout, $from, $to);
        } catch (LedgerException|InvalidArgumentException $e) {
            $error = Books::explain($e);
        }

        if ($document !== null && $request->query('export') === 'xlsx') {
            return ReportController::excel(Layouts::parts($document), $layout->name, 'report-'.$id.'-'.$to);
        }
        if ($document !== null && $request->query('export') === 'csv') {
            return response(Reports::csvOf(Layouts::parts($document)), 200, ['Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => "attachment; filename=\"report-{$id}-{$to}.csv\""]);
        }
        if ($document !== null && ($request->boolean('print') || $request->boolean('pdf'))) {
            return Screens::print($layout->name, 'document', ['d' => $document], ['signatures' => false] + $document);
        }

        return Screens::page($layout->name, 'own-report', ['d' => $document, 'error' => $error, 'from' => $from, 'to' => $to]);
    }
}
