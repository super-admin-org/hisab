<?php

namespace SuperAdmin\Admin\Hisab;

use Illuminate\Contracts\Support\Renderable;
use Illuminate\Routing\Router;
use SuperAdmin\Admin\Admin;
use SuperAdmin\Admin\Hisab\Http\AccountController;
use SuperAdmin\Admin\Hisab\Http\ReportController;
use SuperAdmin\Admin\Hisab\Http\UseCompany;
use SuperAdmin\Admin\Hisab\Http\VoucherController;
use SuperAdmin\Admin\Hisab\Http\YearController;
use SuperAdmin\Admin\Layout\Content;

/**
 * What differs between the screens inside super-admin and on their own: the layout and the signed-in user.
 */
final class Screens
{
    public static function inSuperAdmin(): bool
    {
        return config('hisab.super_admin') && class_exists(Admin::class);
    }

    public static function routes(Router $router): void
    {
        $router->group(['prefix' => 'hisab', 'as' => 'hisab.', 'middleware' => UseCompany::class], function (Router $router) {
            $router->get('/', fn () => redirect()->route('hisab.vouchers'))->name('home');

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

            $router->get('reports/{report}', [ReportController::class, 'show'])
                ->where('report', implode('|', array_keys(ReportController::REPORTS)))->name('reports');
        });
    }

    public static function page(string $title, string $view, array $data = []): Renderable
    {
        $body = view('hisab::'.$view, $data)->render();

        return self::inSuperAdmin()
            ? (new Content)->title($title)->body(view('hisab::frame', ['body' => $body]))
            : view('hisab::layout', ['title' => $title, 'body' => $body, 'manual' => Manuals::forScreen($view, $body)]);
    }

    /** The user as vouchers and the audit log name them. Maker-checker compares these names. */
    public static function actor(): string
    {
        return self::inSuperAdmin()
            ? (string) \SuperAdmin\Admin\Facades\Admin::user()->username
            : 'user:'.data_get(auth()->user(), config('hisab.web.actor'));
    }
}
