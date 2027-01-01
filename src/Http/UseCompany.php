<?php

namespace SuperAdmin\Admin\Hisab\Http;

use Closure;
use Illuminate\Http\Request;
use SuperAdmin\Admin\Hisab\CurrentCompany;
use SuperAdmin\Admin\Hisab\Screens;

/**
 * Opens the current company's books for the whole request, so row-level security applies to every query of a screen.
 */
class UseCompany
{
    public function __construct(private CurrentCompany $company) {}

    public function handle(Request $request, Closure $next)
    {
        $id = $this->company->id();
        if ($id === null) {
            return response(Screens::page(__('Accounting'), 'no-company')->render());
        }

        return $this->company->run($id, fn () => $next($request));
    }
}
