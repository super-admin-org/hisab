<?php

namespace SuperAdmin\Admin\Hisab\Http;

use Illuminate\Routing\Controller;
use SuperAdmin\Admin\Hisab\Books;
use SuperAdmin\Admin\Hisab\CurrentCompany;
use SuperAdmin\Admin\Hisab\Screens;

/** Pages without sign-in. Each needs its long random code and shows one statement or one receipt, nothing else. */
class PublicController extends Controller
{
    public function __construct(private CurrentCompany $company, private Books $books) {}

    public function statement(int $company, string $code)
    {
        return $this->answer($company, function () use ($code) {
            $s = $this->books->table('published_statement')->where('code', $code)->where('is_current', true)->first() ?? abort(404);

            $made = json_decode($s->snapshot, true);

            return isset($made['blocks'])
                ? Screens::paper($made['name'], 'document', ['d' => $made], ['signatures' => false, 'public' => true] + $made)
                : Screens::paper(__('Monthly statement'), 'table', ['table' => $made, 'about' => $s->month, 'links' => null], ['signatures' => false, 'public' => true]);
        });
    }

    public function receipt(int $company, string $key)
    {
        return $this->answer($company, function () use ($key) {
            $r = $this->books->table('receipt')->where('verify_key', $key)->first() ?? abort(404);

            return Screens::paper(__('Receipt check'), 'receipt-check', ['r' => $r], ['signatures' => false, 'public' => true]);
        });
    }

    private function answer(int $company, callable $page)
    {
        // Rendered inside the company, so that the page reads its settings.
        $html = $this->company->run($company, fn () => $this->books->db->table('company')->where('id', $company)->exists() ? $page()->render() : abort(404));

        return response($html)->header('X-Robots-Tag', 'noindex')->header('Referrer-Policy', 'no-referrer');
    }
}
