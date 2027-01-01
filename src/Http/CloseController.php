<?php

namespace SuperAdmin\Admin\Hisab\Http;

use Illuminate\Http\Request;
use SuperAdmin\Admin\Hisab\MonthClose;
use SuperAdmin\Admin\Hisab\Screens;

class CloseController extends Controller
{
    public function index(Request $request, MonthClose $close)
    {
        $month = $request->validate(['month' => ['nullable', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/']])['month'] ?? $close->next();
        $state = $close->state($month);

        return Screens::page(__('Month close'), 'close', $state + [
            'layout' => (int) $this->books->setting('statement_layout'),
            'link' => $state['published'] !== null && config('hisab.public.enabled') ? route('hisab.public.statement', [$this->books->id(), $state['published']->code]) : null,
        ]);
    }

    public function step(Request $request, MonthClose $close, string $month, string $step)
    {
        $money = ['nullable', 'string', 'max:30'];
        $data = $request->validate(['counted' => $money, 'receipts' => $money, 'payments' => $money, 'closing' => $money]);

        return $this->attempt(
            fn () => $step === 'finish' ? $close->lock($month, 'SOFT_LOCK', Screens::actor()) : $close->step($month, $step, $data, Screens::actor()),
            fn () => [route('hisab.close', ['month' => $month]), $step === 'finish' ? __('Month closed.') : __('Saved.')]);
    }
}
