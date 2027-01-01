<?php

namespace SuperAdmin\Admin\Hisab;

use SuperAdmin\Admin\Facades\Admin;
use SuperAdmin\Admin\Manual\Manual;

/**
 * The user manuals of the screens, in English and Bangla. Super-admin 2.1 and later shows them at the bottom of its
 * pages; without super-admin the package's own layout does.
 */
final class Manuals
{
    /** The page of the manual on super-admin.org. */
    private const DOCS = 'hisab';

    /** Add the manuals to the panel. Super-admin 2.0 has none and skips them. */
    public static function register(): void
    {
        if (! class_exists(Manual::class)) {
            return;
        }
        foreach (self::all() as $page) {
            $manual = Manual::make($page['title'])->intro(...$page['intro'])->docs(self::DOCS);
            foreach ($page['needs'] ?? [] as $path => $texts) {
                $manual->needs($path, ...$texts);
            }
            foreach ($page['steps'] as $target => $texts) {
                $manual->step(self::selector($target), ...$texts);
            }
            Admin::manual()->addForExtension($page['path'], $manual);
        }
    }

    /**
     * The manual of a screen for the package's own layout, with only the steps whose part is on the page.
     *
     * @return array{heading: string, intro: string, steps: list<string>, more: string, url: string}|null
     */
    public static function forScreen(string $view, string $html): ?array
    {
        $page = self::all()[$view] ?? null;
        if ($page === null) {
            return null;
        }
        $bangla = str_starts_with(app()->getLocale(), 'bn');
        $steps = array_filter($page['steps'], fn (string $target) => str_contains($html, 'data-manual="'.$target.'"'), ARRAY_FILTER_USE_KEY);

        return [
            'heading' => $bangla ? 'এই পেজটি কীভাবে ব্যবহার করবেন' : 'How to use this page',
            'intro' => $page['intro'][(int) $bangla],
            'steps' => array_values(array_map(fn (array $texts) => $texts[(int) $bangla], $steps)),
            'more' => $bangla ? 'ছবিসহ পূর্ণ ম্যানুয়াল' : 'Full manual with pictures',
            'url' => 'https://super-admin.org/'.($bangla ? 'bn/' : '').'laravel/manual/'.self::DOCS,
        ];
    }

    private static function selector(string $target): string
    {
        return '[data-manual="'.$target.'"]';
    }

    /**
     * Manuals by view. A step's key is the data-manual attribute of the part of the page it talks about.
     *
     * @return array<string, array{path: string, title: string, intro: array{string, string}, needs?: array<string, array{string, string}>, steps: array<string, array{string, string}>}>
     */
    public static function all(): array
    {
        return [
            'vouchers' => [
                'path' => 'hisab/vouchers',
                'title' => 'Vouchers',
                'intro' => [
                    'Every entry in the books is a voucher. One person enters it and another approves it. Only then does it count.',
                    'হিসাবের প্রতিটি এন্ট্রি একটি ভাউচার। একজন এটি লেখেন, আরেকজন অনুমোদন করেন। তার পরেই এটি হিসাবে ধরা হয়।',
                ],
                'needs' => [
                    'hisab/accounts' => ['A voucher moves money between these ledgers.', 'ভাউচার এই লেজারগুলোর মধ্যে টাকা সরায়।'],
                    'hisab/years' => ['The date of a voucher must lie in an open period.', 'ভাউচারের তারিখ একটি খোলা পিরিয়ডের মধ্যে হতে হবে।'],
                ],
                'steps' => [
                    'status-filter' => [
                        'Choose a status and press Show. Submitted lists the vouchers that wait for approval.',
                        'একটি স্ট্যাটাস বেছে Show চাপুন। Submitted বাছলে অনুমোদনের অপেক্ষায় থাকা ভাউচারগুলো দেখা যায়।',
                    ],
                    'new-voucher' => ['Press New voucher to enter one.', 'নতুন ভাউচার লিখতে New voucher চাপুন।'],
                    'voucher-number' => [
                        'Press the number of a voucher to open it. A voucher that is not posted has no number yet.',
                        'ভাউচার খুলতে এর নম্বর চাপুন। যে ভাউচার পোস্ট হয়নি তার এখনো নম্বর নেই।',
                    ],
                ],
            ],
            'voucher-form' => [
                'path' => 'hisab/vouchers/form',
                'title' => 'New voucher',
                'intro' => [
                    'Enter one voucher. It goes to another user for approval, and the balances change only after that.',
                    'একটি ভাউচার লিখুন। এটি অনুমোদনের জন্য আরেকজন ইউজারের কাছে যায়, আর ব্যালান্স বদলায় তার পরে।',
                ],
                'needs' => [
                    'hisab/accounts' => ['Add the ledgers you need first.', 'আগে প্রয়োজনীয় লেজারগুলো যোগ করুন।'],
                ],
                'steps' => [
                    'voucher-type' => ['Choose the type of the voucher. Each type has its own numbers.', 'ভাউচারের ধরন বেছে নিন। প্রতিটি ধরনের নম্বর আলাদা।'],
                    'voucher-date' => ['Choose the date of the transaction. Its period must be open.', 'লেনদেনের তারিখ দিন। ওই তারিখের পিরিয়ড খোলা থাকতে হবে।'],
                    'voucher-narration' => ['Write what the voucher is for.', 'ভাউচারটি কীসের জন্য তা লিখুন।'],
                    'voucher-lines' => [
                        'On each line choose a ledger and type the amount under Debit or under Credit, not both. Empty lines are left out.',
                        'প্রতিটি লাইনে একটি লেজার বেছে Debit অথবা Credit-এ টাকার পরিমাণ লিখুন, দুটোতে নয়। খালি লাইন বাদ যায়।',
                    ],
                    'voucher-submit' => [
                        'Check that both columns have the same total, then press Submit for approval.',
                        'দুই কলামের যোগফল সমান কি না দেখে Submit for approval চাপুন।',
                    ],
                    'voucher-more-lines' => [
                        'Need more lines? Press this link before you type: it opens an empty form.',
                        'আরও লাইন লাগবে? লেখা শুরুর আগেই এই লিংক চাপুন: এটি একটি খালি ফর্ম খোলে।',
                    ],
                ],
            ],
            'voucher' => [
                'path' => 'hisab/vouchers/show',
                'title' => 'Voucher',
                'intro' => [
                    'One voucher in full. A posted voucher is never edited or deleted: to undo it, reverse it.',
                    'একটি ভাউচারের সব তথ্য। পোস্ট হওয়া ভাউচার বদলানো বা মোছা যায় না: ভুল হলে এটি রিভার্স করুন।',
                ],
                'steps' => [
                    'voucher-head' => ['Read the status, the date, and who entered and approved the voucher.', 'স্ট্যাটাস, তারিখ, এবং কে ভাউচারটি লিখেছেন ও অনুমোদন করেছেন তা দেখুন।'],
                    'voucher-body' => ['Check the ledgers and the amounts.', 'লেজার ও টাকার পরিমাণ মিলিয়ে দেখুন।'],
                    'voucher-approve' => [
                        'If all is right, press Approve and post. The voucher gets its number and counts from now on.',
                        'সব ঠিক থাকলে Approve and post চাপুন। ভাউচারটি তার নম্বর পায় এবং এখন থেকে হিসাবে ধরা হয়।',
                    ],
                    'voucher-wait' => ['You entered this voucher, so another user must approve it.', 'ভাউচারটি আপনি লিখেছেন, তাই অন্য একজন ইউজারকে এটি অনুমোদন করতে হবে।'],
                    'voucher-cancel' => ['If it is wrong, press Cancel voucher and enter a new one.', 'ভুল থাকলে Cancel voucher চেপে নতুন একটি লিখুন।'],
                    'voucher-reverse' => [
                        'To undo a posted voucher, give a date and a reason and press Reverse. This makes the opposite voucher, which needs approval too.',
                        'পোস্ট হওয়া ভাউচার বাতিল করতে তারিখ ও কারণ লিখে Reverse চাপুন। এতে একটি উল্টো ভাউচার তৈরি হয়, সেটিরও অনুমোদন লাগে।',
                    ],
                ],
            ],
            'accounts' => [
                'path' => 'hisab/accounts',
                'title' => 'Chart of accounts',
                'intro' => [
                    'All the ledgers of the company in their groups, with the balance of each on a date you choose.',
                    'কোম্পানির সব লেজার গ্রুপ অনুযায়ী, আপনার বেছে নেওয়া তারিখের ব্যালান্সসহ।',
                ],
                'steps' => [
                    'accounts-date' => ['Choose a date and press Show to see the balances at the end of that day.', 'কোনো দিনের শেষের ব্যালান্স দেখতে তারিখ বেছে Show চাপুন।'],
                    'accounts-add' => [
                        'To add a ledger, choose its group, type a new code and a name, and press Add ledger.',
                        'লেজার যোগ করতে এর গ্রুপ বাছুন, নতুন কোড ও নাম লিখুন, তারপর Add ledger চাপুন।',
                    ],
                    'accounts-name' => ['Press the name of a ledger to see its entries.', 'লেজারের এন্ট্রি দেখতে এর নাম চাপুন।'],
                    'accounts-edit' => [
                        'Press Edit to rename an account, or untick Active to switch it off. An account with a balance cannot be switched off.',
                        'নাম বদলাতে Edit চাপুন, বন্ধ করতে Active থেকে টিক তুলে দিন। যে অ্যাকাউন্টে ব্যালান্স আছে তা বন্ধ করা যায় না।',
                    ],
                ],
            ],
            'years' => [
                'path' => 'hisab/years',
                'title' => 'Fiscal years',
                'intro' => [
                    'Open a new fiscal year, and lock the months that are finished so that nobody posts into them.',
                    'নতুন অর্থবছর খুলুন, আর শেষ হওয়া মাসগুলো লক করুন, যাতে কেউ সেখানে পোস্ট করতে না পারেন।',
                ],
                'steps' => [
                    'years-new' => [
                        'To open a year, type a short name such as 2027-28, choose its first day, and press Open year. It must start on the first day of a month.',
                        'বছর খুলতে ছোট একটি নাম লিখুন, যেমন 2027-28, প্রথম দিনটি বাছুন, তারপর Open year চাপুন। বছর কোনো মাসের প্রথম দিনে শুরু হতে হবে।',
                    ],
                    'years-state' => [
                        'Choose the state of a period and press Save. With Soft lock or Locked nobody can post into it from these screens. Open allows it again.',
                        'পিরিয়ডের অবস্থা বেছে Save চাপুন। Soft lock বা Locked দিলে এই পেজগুলো থেকে ওই পিরিয়ডে পোস্ট করা যায় না। Open দিলে আবার করা যায়।',
                    ],
                ],
            ],
            'report' => [
                'path' => 'hisab/reports/show',
                'title' => 'Accounting reports',
                'intro' => [
                    'The books between two dates. Only posted vouchers count.',
                    'দুটি তারিখের মধ্যের হিসাব। শুধু পোস্ট হওয়া ভাউচার ধরা হয়।',
                ],
                'steps' => [
                    'report-account' => ['Choose the ledger to read.', 'যে লেজার দেখতে চান তা বাছুন।'],
                    'report-dates' => ['Choose the first and the last day, then press Show.', 'প্রথম ও শেষ দিন বেছে Show চাপুন।'],
                    'report-trial-balance' => [
                        'Each ledger shows its opening balance, its movement and its closing balance. Debit is positive, credit is negative. Press a name to see its entries.',
                        'প্রতিটি লেজারের শুরুর ব্যালান্স, লেনদেন ও শেষের ব্যালান্স দেখা যায়। ডেবিট ধনাত্মক, ক্রেডিট ঋণাত্মক। এন্ট্রি দেখতে নাম চাপুন।',
                    ],
                    'report-ledger' => ['Follow the balance from entry to entry. Press a number to open the voucher.', 'একের পর এক এন্ট্রিতে ব্যালান্স দেখুন। ভাউচার খুলতে নম্বর চাপুন।'],
                    'report-day-book' => ['Every posted line, day by day. Press a number to open the voucher.', 'দিন অনুযায়ী পোস্ট হওয়া প্রতিটি লাইন। ভাউচার খুলতে নম্বর চাপুন।'],
                    'report-receipts-payments' => [
                        'Read the cash and bank money you started with, what came in, what went out, and what is left.',
                        'শুরুতে নগদ ও ব্যাংকে কত ছিল, কত এসেছে, কত গেছে আর কত আছে তা দেখুন।',
                    ],
                ],
            ],
        ];
    }
}
