<?php

namespace SuperAdmin\Admin\Hisab;

use Illuminate\Contracts\Support\Renderable;
use Illuminate\Routing\Router;
use Illuminate\Support\Str;
use SuperAdmin\Admin\Admin;
use SuperAdmin\Admin\Hisab\Http\AccountController;
use SuperAdmin\Admin\Hisab\Http\ApprovalController;
use SuperAdmin\Admin\Hisab\Http\BankController;
use SuperAdmin\Admin\Hisab\Http\BudgetController;
use SuperAdmin\Admin\Hisab\Http\CloseController;
use SuperAdmin\Admin\Hisab\Http\DueController;
use SuperAdmin\Admin\Hisab\Http\EntryController;
use SuperAdmin\Admin\Hisab\Http\ImportController;
use SuperAdmin\Admin\Hisab\Http\LayoutController;
use SuperAdmin\Admin\Hisab\Http\OverviewController;
use SuperAdmin\Admin\Hisab\Http\PayrollController;
use SuperAdmin\Admin\Hisab\Http\PublicController;
use SuperAdmin\Admin\Hisab\Http\ReportController;
use SuperAdmin\Admin\Hisab\Http\SettingController;
use SuperAdmin\Admin\Hisab\Http\SetupController;
use SuperAdmin\Admin\Hisab\Http\UseCompany;
use SuperAdmin\Admin\Hisab\Http\VoucherController;
use SuperAdmin\Admin\Hisab\Http\YearController;
use SuperAdmin\Admin\Layout\Content;

/**
 * The screens, and what differs between them inside super-admin and on their own: the layout and the signed-in user.
 */
final class Screens
{
    public static function inSuperAdmin(): bool
    {
        return config('hisab.super_admin') && class_exists(Admin::class);
    }

    /** @return array<string, array{icon: string, items: array<string, array{0: string, 1: string}>}> group => path => [title, icon] */
    public static function menu(): array
    {
        $icons = ['trial-balance' => 'icon-balance-scale', 'ledger' => 'icon-book-open', 'day-book' => 'icon-calendar-day', 'receipts-payments' => 'icon-exchange-alt'];
        $reports = $setup = [];
        foreach (Reports::ALL as $name => [$title]) {
            $reports['hisab/reports/'.$name] = [$title, $icons[$name] ?? 'icon-chart-bar'];
        }
        $reports['hisab/reports/own'] = ['Your own reports', 'icon-file-alt'];
        foreach (Setup::PAGES as $name => $title) {
            $setup['hisab/setup/'.$name] = [$title, 'icon-cog'];
        }

        return [
            'Daily work' => ['icon' => 'icon-edit', 'items' => [
                'hisab/overview' => ['Overview', 'icon-chart-line'], 'hisab/entries' => ['Entries', 'icon-money-bill'], 'hisab/approvals' => ['Approvals', 'icon-check'],
                'hisab/dues' => ['Dues', 'icon-hand-holding-usd'], 'hisab/payroll' => ['Payroll', 'icon-users'], 'hisab/bank' => ['Bank reconciliation', 'icon-university'],
                'hisab/close' => ['Month close', 'icon-lock'], 'hisab/vouchers' => ['Vouchers', 'icon-file-alt'],
            ]],
            'Reports' => ['icon' => 'icon-chart-bar', 'items' => $reports],
            'Setup' => ['icon' => 'icon-cog', 'items' => [
                'hisab/settings' => ['Settings', 'icon-cog'], 'hisab/accounts' => ['Chart of accounts', 'icon-list'], 'hisab/years' => ['Fiscal years', 'icon-calendar'],
                'hisab/opening' => ['Opening balances', 'icon-flag'], 'hisab/budget' => ['Budget', 'icon-bullseye'], 'hisab/import' => ['Import', 'icon-upload'],
            ] + $setup + ['hisab/setup/layouts' => ['Report designer', 'icon-pencil-alt']]],
        ];
    }

    public static function routes(Router $router): void
    {
        $router->group(['prefix' => 'hisab', 'as' => 'hisab.', 'middleware' => UseCompany::class], function (Router $router) {
            $router->get('/', fn () => redirect()->route('hisab.overview'))->name('home');
            $router->get('overview', [OverviewController::class, 'index'])->name('overview');

            $router->get('entries', [EntryController::class, 'index'])->name('entries');
            $router->get('entries/create', [EntryController::class, 'create'])->name('entries.create');
            $router->post('entries', [EntryController::class, 'store'])->name('entries.store');
            $router->get('entries/{id}', [EntryController::class, 'show'])->whereNumber('id')->name('entries.show');
            $router->get('entries/{id}/edit', [EntryController::class, 'edit'])->whereNumber('id')->name('entries.edit');
            $router->put('entries/{id}', [EntryController::class, 'update'])->whereNumber('id')->name('entries.update');
            $router->delete('entries/{id}', [EntryController::class, 'discard'])->whereNumber('id')->name('entries.discard');
            $router->get('entries/{id}/files/{file}', [EntryController::class, 'file'])->whereNumber('id')->whereNumber('file')->name('entries.file');
            $router->get('receipts/{id}', [EntryController::class, 'receipt'])->whereNumber('id')->name('receipts.show');

            // Everything that needs the right to approve is under this path, so one permission covers it.
            $router->get('approvals', [ApprovalController::class, 'index'])->name('approvals');
            $router->post('approvals/entries/{id}/{action}', [ApprovalController::class, 'entry'])->whereNumber('id')->where('action', 'approve|return|cancel')->name('approvals.entry');
            $router->post('approvals/payroll/{id}/{action}', [ApprovalController::class, 'payroll'])->whereNumber('id')->where('action', 'approve|return|cancel')->name('approvals.payroll');
            $router->post('approvals/budget/{year}', [ApprovalController::class, 'budget'])->whereNumber('year')->name('approvals.budget');
            $router->post('approvals/close/{month}/{action}', [ApprovalController::class, 'close'])->where('month', '\d{4}-\d{2}')->where('action', 'approve|lock|reopen|publish|withdraw')->name('approvals.close');

            $router->get('dues', [DueController::class, 'index'])->name('dues');
            $router->post('dues', [DueController::class, 'run'])->name('dues.run');
            $router->post('dues/{id}/{action}', [DueController::class, 'act'])->whereNumber('id')->where('action', 'waive|cancel')->name('dues.act');

            $router->get('payroll', [PayrollController::class, 'index'])->name('payroll');
            $router->post('payroll', [PayrollController::class, 'store'])->name('payroll.store');
            $router->get('payroll/{id}', [PayrollController::class, 'show'])->whereNumber('id')->name('payroll.show');
            $router->put('payroll/{id}', [PayrollController::class, 'update'])->whereNumber('id')->name('payroll.update');
            $router->post('payroll/{id}/{action}', [PayrollController::class, 'act'])->whereNumber('id')->where('action', 'submit|book|pay|discard')->name('payroll.act');

            $router->get('bank', [BankController::class, 'index'])->name('bank');
            $router->post('bank', [BankController::class, 'store'])->name('bank.store');
            $router->get('bank/{id}', [BankController::class, 'show'])->whereNumber('id')->name('bank.show');
            $router->put('bank/{id}', [BankController::class, 'update'])->whereNumber('id')->name('bank.update');
            $router->delete('bank/{id}', [BankController::class, 'discard'])->whereNumber('id')->name('bank.discard');

            $router->get('close', [CloseController::class, 'index'])->name('close');
            $router->post('close/{month}/{step}', [CloseController::class, 'step'])->where('month', '\d{4}-\d{2}')->where('step', 'cash|bank|warnings|checks|compared|finish')->name('close.step');

            $router->get('budget', [BudgetController::class, 'index'])->name('budget');
            $router->post('budget', [BudgetController::class, 'store'])->name('budget.store');

            $router->get('accounts', [AccountController::class, 'index'])->name('accounts');
            $router->post('accounts', [AccountController::class, 'store'])->name('accounts.store');
            $router->put('accounts/{code}', [AccountController::class, 'update'])->name('accounts.update');

            $router->get('vouchers', [VoucherController::class, 'index'])->name('vouchers');
            $router->get('vouchers/create', [VoucherController::class, 'create'])->name('vouchers.create');
            $router->post('vouchers', [VoucherController::class, 'store'])->name('vouchers.store');
            $router->get('vouchers/{id}', [VoucherController::class, 'show'])->whereNumber('id')->name('vouchers.show');
            $router->post('vouchers/{id}/{action}', [VoucherController::class, 'act'])->whereNumber('id')
                ->where('action', 'approve|cancel|reverse')->name('vouchers.act');

            $router->get('years', [YearController::class, 'index'])->name('years');
            $router->post('years', [YearController::class, 'store'])->name('years.store');
            $router->post('years/{code}/periods/{no}', [YearController::class, 'lock'])->whereNumber('no')->name('years.lock');

            $router->get('opening', [ImportController::class, 'opening'])->name('opening');
            $router->post('opening', [ImportController::class, 'storeOpening'])->name('opening.store');
            $router->get('import', [ImportController::class, 'index'])->name('import');
            $router->post('import', [ImportController::class, 'check'])->name('import.check');
            $router->post('import/commit', [ImportController::class, 'commit'])->name('import.commit');

            $router->get('settings', [SettingController::class, 'edit'])->name('settings');
            $router->put('settings', [SettingController::class, 'update'])->name('settings.update');
            $router->post('setup/heads/from-chart', [SetupController::class, 'heads'])->name('setup.heads.chart');
            // Each list has a path of its own, and so its own manual.
            foreach (array_keys(Setup::PAGES) as $page) {
                $router->get('setup/'.$page, [SetupController::class, 'index'])->name('setup.'.$page);
                $router->post('setup/'.$page, [SetupController::class, 'save'])->name('setup.'.$page.'.save');
            }

            $router->get('setup/layouts', [LayoutController::class, 'index'])->name('layouts');
            $router->post('setup/layouts', [LayoutController::class, 'store'])->name('layouts.store');
            $router->get('setup/layouts/{id}', [LayoutController::class, 'edit'])->whereNumber('id')->name('layouts.edit');
            $router->put('setup/layouts/{id}', [LayoutController::class, 'update'])->whereNumber('id')->name('layouts.update');
            $router->delete('setup/layouts/{id}', [LayoutController::class, 'destroy'])->whereNumber('id')->name('layouts.destroy');
            $router->post('setup/layouts/{id}/blocks', [LayoutController::class, 'add'])->whereNumber('id')->name('layouts.add');
            $router->post('setup/layouts/{id}/blocks/{block}', [LayoutController::class, 'block'])->whereNumber('id')->where('block', '[a-z0-9]{8}')->name('layouts.block');

            $router->get('reports/own', [LayoutController::class, 'own'])->name('reports.own');
            $router->get('reports/own/{id}', [LayoutController::class, 'show'])->whereNumber('id')->name('reports.own.show');
            $router->get('reports/{report}', [ReportController::class, 'show'])
                ->where('report', implode('|', array_keys(Reports::ALL)))->name('reports');
        });
    }

    /** What anyone may open without signing in: published statements and the check of a receipt. */
    public static function publicRoutes(Router $router): void
    {
        $router->get('hisab/public/{company}/{code}', [PublicController::class, 'statement'])->whereNumber('company')->where('code', '[a-z0-9]{24}')->name('hisab.public.statement');
        $router->get('hisab/public/{company}/receipt/{key}', [PublicController::class, 'receipt'])->whereNumber('company')->where('key', '[a-z0-9]{24}')->name('hisab.public.receipt');
    }

    public static function page(string $title, string $view, array $data = []): Renderable
    {
        $body = view('hisab::'.$view, $data)->render();

        return self::inSuperAdmin()
            ? (new Content)->title($title)->body(view('hisab::frame', ['body' => $body]))
            : view('hisab::layout', ['title' => $title, 'body' => $body, 'manual' => Manuals::forScreen($data['manual'] ?? $view, $body)]);
    }

    /** A page to print, or the same page as a PDF file when the address asks for one. */
    public static function print(string $title, string $view, array $data = [], array $options = [])
    {
        $page = self::paper($title, $view, $data, $options);
        if (! request()->boolean('pdf') || ! Pdf::available()) {
            return $page;
        }
        $file = (Str::slug($title) ?: 'hisab').'.pdf';

        return response(Pdf::make($page->with('pdf', null)->render(), $title, (bool) ($options['landscape'] ?? false)), 200,
            ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'attachment; filename="'.$file.'"']);
    }

    /**
     * The letterhead of the company, the body, and lines for signatures.
     *
     * @param  array{signatures?: bool, letterhead?: bool, heading?: bool, landscape?: bool, public?: bool}  $options
     */
    public static function paper(string $title, string $view, array $data = [], array $options = []): \Illuminate\Contracts\View\View
    {
        $books = app(Books::class);
        $signatures = $options['signatures'] ?? true;

        return view('hisab::paper', [
            'letterhead' => $options['letterhead'] ?? true, 'heading' => $options['heading'] ?? true, 'landscape' => $options['landscape'] ?? false,
            'pdf' => Pdf::available() && ! ($options['public'] ?? false) ? request()->fullUrlWithQuery(['pdf' => 1]) : null,
            'title' => $title, 'body' => view('hisab::'.$view, $data)->render(), 'company' => $books->company(), 'address' => $books->setting('address'), 'phone' => $books->setting('phone'),
            'logo' => $books->setting('logo'), 'signatures' => $signatures ? array_filter(array_map('trim', explode(',', $books->setting('signatures')))) : [],
        ]);
    }

    /** The user as vouchers and the audit log name them. Maker-checker compares these names. */
    public static function actor(): string
    {
        return self::inSuperAdmin()
            ? (string) \SuperAdmin\Admin\Facades\Admin::user()->username
            : 'user:'.data_get(auth()->user(), config('hisab.web.actor'));
    }
}
