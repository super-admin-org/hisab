<?php

namespace SuperAdmin\Admin\Hisab\Http;

use Closure;
use Illuminate\Routing\Controller as Base;
use InvalidArgumentException;
use OpenHisab\LedgerException;
use SuperAdmin\Admin\Hisab\Books;
use SuperAdmin\Admin\Hisab\NeedsConfirmation;

abstract class Controller extends Base
{
    public function __construct(protected Books $books) {}

    /**
     * Do something for a form. When it is refused, the user is back in the form with the reason and what they typed.
     *
     * @param  Closure(mixed): array{0: string, 1: string}  $done  takes the result, returns where to go and what to say
     */
    protected function attempt(Closure $do, Closure $done)
    {
        try {
            $result = $do();
        } catch (NeedsConfirmation $e) {
            return back()->withInput()->with('hisab_warnings', $e->warnings);
        } catch (LedgerException|InvalidArgumentException $e) {
            return back()->withInput()->withErrors(Books::explain($e));
        }
        [$url, $message] = $done($result);

        return redirect($url)->with('hisab', $message);
    }
}
