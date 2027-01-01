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
        $pages = self::pages();
        // [[Show]] in a Bangla text is the button as the Bangla screen calls it.
        array_walk_recursive($pages, fn (string &$text) => $text = preg_replace_callback('/\[\[(.+?)\]\]/', fn ($m) => __($m[1], [], 'bn'), $text));

        return $pages;
    }

    private static function pages(): array
    {
        return [
            'overview' => [
                'path' => 'hisab/overview',
                'title' => 'Overview',
                'intro' => [
                    'Where the money stands today, and what is waiting for you.',
                    'আজ টাকা কোথায় কত আছে, আর কোন কাজগুলো আপনার অপেক্ষায় আছে।',
                ],
                'steps' => [
                    'overview-start' => [
                        'Start by making the income and expense heads. Press the link.',
                        'শুরুতে আয় ও ব্যয়ের খাত তৈরি করুন। লিংকটি চাপুন।',
                    ],
                    'overview-new' => [
                        'Press Receive money, Pay money or Move money to enter something new.',
                        'নতুন কিছু লিখতে [[Receive money]], [[Pay money]] বা [[Move money]] চাপুন।',
                    ],
                    'overview-money' => [
                        'See how much is in each cash and bank account now. Press a name to see its entries.',
                        'এখন কোন নগদ ও ব্যাংক হিসাবে কত আছে দেখুন। এন্ট্রি দেখতে নাম চাপুন।',
                    ],
                    'overview-waiting' => [
                        'This list shows unfinished work. Press a line to open it.',
                        'অসমাপ্ত কাজগুলো এই তালিকায় আছে। খুলতে একটি লাইন চাপুন।',
                    ],
                    'overview-months' => [
                        'Compare what came in and what went out in the last six months.',
                        'গত ছয় মাসে কত এসেছে আর কত গেছে তুলনা করুন।',
                    ],
                ],
            ],
            'entries' => [
                'path' => 'hisab/entries',
                'title' => 'Entries',
                'intro' => [
                    'All the money received, paid and moved, newest first.',
                    'যত টাকা এসেছে, গেছে ও এক হিসাব থেকে আরেক হিসাবে গেছে তার তালিকা, নতুনগুলো আগে।',
                ],
                'needs' => [
                    'hisab/setup/heads' => ['An entry is made under one of these heads.', 'প্রতিটি এন্ট্রি এই খাতগুলোর একটির অধীনে হয়।'],
                ],
                'steps' => [
                    'entries-new' => [
                        'Press one of these buttons to make a new entry.',
                        'নতুন এন্ট্রি করতে এই বাটনগুলোর একটি চাপুন।',
                    ],
                    'entries-filter' => [
                        'To find an entry, choose dates, a status, a head or a party, or type some words. Then press Show.',
                        'এন্ট্রি খুঁজতে তারিখ, অবস্থা, খাত বা পক্ষ বাছুন, অথবা কিছু শব্দ লিখুন। তারপর [[Show]] চাপুন।',
                    ],
                    'entries-number' => [
                        'Press a number to open the entry. # means that it is not posted yet.',
                        'এন্ট্রি খুলতে নম্বর চাপুন। # থাকলে এটি এখনো পোস্ট হয়নি।',
                    ],
                ],
            ],
            'entry-form' => [
                'path' => 'hisab/entries/form',
                'title' => 'New entry',
                'intro' => [
                    'Enter money that you received, paid or moved. You do not need to know debit and credit.',
                    'টাকা পেলে, দিলে বা সরালে এখানে লিখুন। ডেবিট-ক্রেডিট জানার দরকার নেই।',
                ],
                'needs' => [
                    'hisab/setup/heads' => ['Make the heads first.', 'আগে খাত তৈরি করুন।'],
                ],
                'steps' => [
                    'entry-kind' => [
                        'First choose the kind, then what the money is for. The form below changes to fit.',
                        'আগে ধরন বাছুন, তারপর টাকাটা কীসের জন্য। নিচের ফর্ম সেই অনুযায়ী বদলায়।',
                    ],
                    'entry-warnings' => [
                        'Read each warning. If the entry is right, tick the box and save again.',
                        'প্রতিটি সতর্কবার্তা পড়ুন। এন্ট্রি ঠিক থাকলে ঘরে টিক দিয়ে আবার সেভ করুন।',
                    ],
                    'entry-main' => [
                        'Write the date and the amount, and choose the account where the money came in or went out.',
                        'তারিখ ও পরিমাণ লিখুন, আর যে হিসাবে টাকা এসেছে বা যেখান থেকে গেছে সেটি বাছুন।',
                    ],
                    'entry-more' => [
                        'Fill in who the money is from or for, and a short text. Fields with * are required.',
                        'কার কাছ থেকে বা কাকে, তা এবং ছোট একটি বিবরণ দিন। * চিহ্নের ঘর পূরণ করতেই হবে।',
                    ],
                    'entry-files' => [
                        'Attach a picture or PDF of the bill, if you have one.',
                        'বিলের ছবি বা PDF থাকলে যোগ করুন।',
                    ],
                    'entry-save' => [
                        'Press Save entry. Depending on the settings it is posted at once or waits for approval.',
                        '[[Save entry]] চাপুন। সেটিংস অনুযায়ী এটি সাথে সাথে পোস্ট হয় বা অনুমোদনের অপেক্ষায় থাকে।',
                    ],
                ],
            ],
            'entry' => [
                'path' => 'hisab/entries/show',
                'title' => 'Entry',
                'intro' => [
                    'One entry in full, with its voucher, receipt and files.',
                    'একটি এন্ট্রির সব তথ্য, ভাউচার, রসিদ ও ফাইলসহ।',
                ],
                'steps' => [
                    'entry-facts' => [
                        'Check the amount, the date and who entered it.',
                        'পরিমাণ, তারিখ ও কে লিখেছেন দেখে নিন।',
                    ],
                    'entry-receipt' => [
                        'Press the number of the receipt to open and print it. If it has a code, anyone can scan it to check the receipt.',
                        'রসিদ খুলে প্রিন্ট করতে এর নম্বর চাপুন। কোড থাকলে যে কেউ স্ক্যান করে রসিদটি যাচাই করতে পারেন।',
                    ],
                    'entry-approve' => [
                        'If all is right, press Approve and post.',
                        'সব ঠিক থাকলে [[Approve and post]] চাপুন।',
                    ],
                    'entry-return' => [
                        'If something is wrong, write what, and press Send back. The person who entered it can correct it.',
                        'ভুল থাকলে কী ভুল লিখে [[Send back]] চাপুন। যিনি লিখেছেন তিনি ঠিক করতে পারবেন।',
                    ],
                    'entry-change' => [
                        'Press Change to correct an entry that is not posted.',
                        'পোস্ট হয়নি এমন এন্ট্রি ঠিক করতে [[Change]] চাপুন।',
                    ],
                    'entry-undo' => [
                        'A posted entry cannot be changed. Write a reason and press Cancel entry, then enter a corrected copy.',
                        'পোস্ট হওয়া এন্ট্রি বদলানো যায় না। কারণ লিখে [[Cancel entry]] চাপুন, তারপর ঠিক করা কপি লিখুন।',
                    ],
                    'entry-correct' => [
                        'Press Enter a corrected copy. The form opens with the old values, and you change only what was wrong.',
                        '[[Enter a corrected copy]] চাপুন। আগের তথ্যসহ ফর্ম খোলে, শুধু ভুলটুকু বদলান।',
                    ],
                ],
            ],
            'approvals' => [
                'path' => 'hisab/approvals',
                'title' => 'Approvals',
                'intro' => [
                    'Everything that waits for a second person.',
                    'দ্বিতীয় একজনের অনুমোদনের অপেক্ষায় থাকা সবকিছু।',
                ],
                'steps' => [
                    'approvals-entries' => [
                        'Read each entry and its warnings. Press its number for details, or Approve to post it. You cannot approve your own.',
                        'প্রতিটি এন্ট্রি ও এর সতর্কবার্তা পড়ুন। বিস্তারিত দেখতে নম্বর চাপুন, পোস্ট করতে [[Approve]] চাপুন। নিজের এন্ট্রি নিজে অনুমোদন করা যায় না।',
                    ],
                    'approvals-other' => [
                        'Salary runs, budgets and vouchers are approved on their own pages. Press a line to open it.',
                        'বেতন, বাজেট ও ভাউচার নিজ নিজ পেজে অনুমোদন হয়। খুলতে একটি লাইন চাপুন।',
                    ],
                ],
            ],
            'dues' => [
                'path' => 'hisab/dues',
                'title' => 'Dues',
                'intro' => [
                    'What tenants, members or others owe you each month, and what they have paid.',
                    'ভাড়াটিয়া, সদস্য বা অন্যরা প্রতি মাসে কত দেবেন, আর কত দিয়েছেন।',
                ],
                'needs' => [
                    'hisab/setup/plans' => ['Say here who owes what.', 'কে কত দেবেন তা এখানে লিখুন।'],
                ],
                'steps' => [
                    'dues-run' => [
                        'Write the month and press Make the dues of this month. You may press it again: nothing is made twice.',
                        'মাস লিখে [[Make the dues of this month]] চাপুন। আবার চাপলেও কোনো পাওনা দুবার তৈরি হয় না।',
                    ],
                    'dues-filter' => [
                        'Choose which dues to see and press Show.',
                        'কোন পাওনা দেখবেন বেছে [[Show]] চাপুন।',
                    ],
                    'dues-act' => [
                        'Press Receive when the money comes: the entry form opens, filled in. To let a due go, waive it with a reason.',
                        'টাকা এলে [[Receive]] চাপুন: পূরণ করা এন্ট্রি ফর্ম খোলে। পাওনা মাফ করতে কারণ লিখে মওকুফ করুন।',
                    ],
                ],
            ],
            'payroll' => [
                'path' => 'hisab/payroll',
                'title' => 'Payroll',
                'intro' => [
                    'The salaries of each month.',
                    'প্রতি মাসের বেতন।',
                ],
                'needs' => [
                    'hisab/setup/pay-components' => ['Basic pay, allowances and deductions.', 'মূল বেতন, ভাতা ও কর্তন।'],
                    'hisab/setup/employees' => ['The employees and their pay.', 'কর্মী ও তাদের বেতন।'],
                ],
                'steps' => [
                    'payroll-new' => [
                        'Write the month and press Make a salary run. All employees of that month are in it with their pay.',
                        'মাস লিখে [[Make a salary run]] চাপুন। ওই মাসের সব কর্মী তাদের বেতনসহ এতে থাকেন।',
                    ],
                    'payroll-month' => [
                        'Press a month to check, approve, pay or print it.',
                        'যাচাই, অনুমোদন, পরিশোধ বা প্রিন্ট করতে একটি মাস চাপুন।',
                    ],
                ],
            ],
            'payroll-run' => [
                'path' => 'hisab/payroll/show',
                'title' => 'Salary run',
                'intro' => [
                    'The salaries of one month, from the draft to the payment.',
                    'এক মাসের বেতন, খসড়া থেকে পরিশোধ পর্যন্ত।',
                ],
                'steps' => [
                    'run-state' => [
                        'See how far the run is. Press Print for a sheet that the staff can sign.',
                        'কাজ কতদূর এগিয়েছে দেখুন। কর্মীরা সই করতে পারেন এমন শিট পেতে [[Print]] চাপুন।',
                    ],
                    'run-amounts' => [
                        'Correct the amounts of this month. Tick Take out to leave an employee out.',
                        'এই মাসের পরিমাণগুলো ঠিক করুন। কোনো কর্মীকে বাদ দিতে [[Take out]]-এ টিক দিন।',
                    ],
                    'run-save' => [
                        'Press Save amounts after a change.',
                        'বদলানোর পরে [[Save amounts]] চাপুন।',
                    ],
                    'run-submit' => [
                        'When all is right, press Send for approval.',
                        'সব ঠিক হলে [[Send for approval]] চাপুন।',
                    ],
                    'run-approve' => [
                        'Another user checks the sheet and presses Approve.',
                        'অন্য একজন ইউজার শিট দেখে [[Approve]] চাপেন।',
                    ],
                    'run-book' => [
                        'Press Book as salaries to pay. The expense then counts in the month of the work.',
                        '[[Book as salaries to pay]] চাপুন। এতে খরচ কাজের মাসেই ধরা হয়।',
                    ],
                    'run-pay' => [
                        'After you paid, write the day and the account, and press Record the payment.',
                        'বেতন দেওয়ার পরে তারিখ ও হিসাব দিয়ে [[Record the payment]] চাপুন।',
                    ],
                    'run-cancel' => [
                        'If the run was wrong, write a reason and press Cancel this run. Its vouchers are reversed.',
                        'ভুল হলে কারণ লিখে [[Cancel this run]] চাপুন। এর ভাউচারগুলো রিভার্স হয়।',
                    ],
                ],
            ],
            'bank' => [
                'path' => 'hisab/bank',
                'title' => 'Bank reconciliation',
                'intro' => [
                    'Compare a bank account in the books with the statement of the bank.',
                    'বইয়ের ব্যাংক হিসাব ব্যাংকের স্টেটমেন্টের সাথে মেলান।',
                ],
                'steps' => [
                    'bank-new' => [
                        'Choose the bank account, write the date and the balance of the bank statement, and press Start.',
                        'ব্যাংক হিসাব বাছুন, স্টেটমেন্টের তারিখ ও ব্যালান্স লিখে [[Start]] চাপুন।',
                    ],
                    'bank-open' => [
                        'Press a date to open a reconciliation.',
                        'একটি মিলকরণ খুলতে তারিখ চাপুন।',
                    ],
                ],
            ],
            'bank-show' => [
                'path' => 'hisab/bank/show',
                'title' => 'Reconciliation',
                'intro' => [
                    'Tick what the bank shows. What is left explains the difference.',
                    'ব্যাংক যা দেখাচ্ছে তাতে টিক দিন। যা বাকি থাকে তা থেকেই পার্থক্য বোঝা যায়।',
                ],
                'steps' => [
                    'bank-statement' => [
                        'The difference must be zero at the end.',
                        'শেষে পার্থক্য শূন্য হতে হবে।',
                    ],
                    'bank-lines' => [
                        'Tick each line that is on the bank statement.',
                        'স্টেটমেন্টে আছে এমন প্রতিটি লাইনে টিক দিন।',
                    ],
                    'bank-save' => [
                        'Press Save and work out to see the new difference.',
                        'নতুন পার্থক্য দেখতে [[Save and work out]] চাপুন।',
                    ],
                    'bank-finish' => [
                        'When the difference is zero, press Save and finish. A bank charge that is missing in the books must be entered first.',
                        'পার্থক্য শূন্য হলে [[Save and finish]] চাপুন। বইয়ে নেই এমন ব্যাংক চার্জ আগে এন্ট্রি করুন।',
                    ],
                ],
            ],
            'close' => [
                'path' => 'hisab/close',
                'title' => 'Month close',
                'intro' => [
                    'Finish a month step by step, so that its figures stay as they are.',
                    'ধাপে ধাপে একটি মাস শেষ করুন, যাতে এর হিসাব আর না বদলায়।',
                ],
                'steps' => [
                    'close-month' => [
                        'The oldest unfinished month is shown. Write another month and press Show to change it.',
                        'সবচেয়ে পুরোনো অসমাপ্ত মাস দেখানো হয়। বদলাতে অন্য মাস লিখে [[Show]] চাপুন।',
                    ],
                    'close-waiting' => [
                        'First approve or cancel all that waits in this month.',
                        'আগে এই মাসের অপেক্ষমাণ সবকিছু অনুমোদন বা বাতিল করুন।',
                    ],
                    'close-cash' => [
                        'Count the cash, write the amount and press Save.',
                        'নগদ টাকা গুনে পরিমাণ লিখুন, তারপর [[Save]] চাপুন।',
                    ],
                    'close-bank' => [
                        'Compare the bank with its statement, then press The bank is checked.',
                        'ব্যাংক স্টেটমেন্টের সাথে মিলিয়ে [[The bank is checked]] চাপুন।',
                    ],
                    'close-warnings' => [
                        'Read the entries that were saved with a warning.',
                        'সতর্কবার্তাসহ সেভ হওয়া এন্ট্রিগুলো পড়ুন।',
                    ],
                    'close-checks' => [
                        'Press Check now. It looks for faults in the books.',
                        '[[Check now]] চাপুন। এটি হিসাবে কোনো ত্রুটি আছে কি না দেখে।',
                    ],
                    'close-finish' => [
                        'When all steps have a tick, press Close the month.',
                        'সব ধাপে টিক থাকলে [[Close the month]] চাপুন।',
                    ],
                    'close-approve' => [
                        'The committee or manager approves the month and then locks it.',
                        'কমিটি বা ব্যবস্থাপক মাসটি অনুমোদন করে লক করেন।',
                    ],
                    'close-publish' => [
                        'Press Print for the statement of the month, or Publish to give it a public link.',
                        'মাসের বিবরণী পেতে [[Print]] চাপুন, বা পাবলিক লিংক দিতে [[Publish]] চাপুন।',
                    ],
                    'close-reopen' => [
                        'Only if something must be corrected: write why and press Open again. All steps must then be done again.',
                        'শুধু সংশোধন দরকার হলে: কারণ লিখে [[Open again]] চাপুন। তখন সব ধাপ আবার করতে হবে।',
                    ],
                    'close-compare' => [
                        'In the first months, write the totals of your old books here to compare them.',
                        'প্রথম কয়েক মাস পুরোনো খাতার মোটগুলো এখানে লিখে মিলিয়ে দেখুন।',
                    ],
                ],
            ],
            'budget' => [
                'path' => 'hisab/budget',
                'title' => 'Budget',
                'intro' => [
                    'Plan the income and expense of a year. Entries over the budget show a warning.',
                    'বছরের আয় ও ব্যয়ের পরিকল্পনা করুন। বাজেটের বেশি খরচে সতর্কবার্তা আসে।',
                ],
                'steps' => [
                    'budget-choose' => [
                        'Choose the year and a ledger, and press Choose.',
                        'বছর ও একটি লেজার বেছে [[Choose]] চাপুন।',
                    ],
                    'budget-amounts' => [
                        'Write one amount for the whole year, or an amount for each month. Press Save.',
                        'পুরো বছরের একটি পরিমাণ, অথবা প্রতি মাসের পরিমাণ লিখুন। [[Save]] চাপুন।',
                    ],
                    'budget-approve' => [
                        'Another user presses Approve. The warnings start after that.',
                        'অন্য একজন ইউজার [[Approve]] চাপেন। এর পর থেকে সতর্কবার্তা আসে।',
                    ],
                ],
            ],
            'opening' => [
                'path' => 'hisab/opening',
                'title' => 'Opening balances',
                'intro' => [
                    'What you had and owed on the day the books start. Enter it once.',
                    'হিসাব শুরুর দিনে আপনার যা ছিল ও দেনা ছিল। একবারই লিখতে হয়।',
                ],
                'steps' => [
                    'opening-rows' => [
                        'Write cash, bank and other things you own under Debit, and what you owe under Credit.',
                        'নগদ, ব্যাংক ও অন্যান্য সম্পদ [[Debit]]-এ, আর দেনা [[Credit]]-এ লিখুন।',
                    ],
                    'opening-parties' => [
                        'For money that a party owes you or you owe a party, choose the ledger and the party.',
                        'কোনো পক্ষের কাছে পাওনা বা দেনা থাকলে লেজার ও পক্ষ বাছুন।',
                    ],
                    'opening-save' => [
                        'Press Submit for approval. Another user approves the voucher.',
                        '[[Submit for approval]] চাপুন। অন্য একজন ইউজার ভাউচারটি অনুমোদন করবেন।',
                    ],
                ],
            ],
            'import' => [
                'path' => 'hisab/import',
                'title' => 'Import',
                'intro' => [
                    'Bring in long lists from Excel: parties, staff, dues or opening balances.',
                    'এক্সেল থেকে লম্বা তালিকা আনুন: পক্ষ, কর্মী, পাওনা বা প্রারম্ভিক ব্যালান্স।',
                ],
                'steps' => [
                    'import-columns' => [
                        'Press Empty file to get the columns. Fill it in Excel and save it as CSV UTF-8.',
                        'কলামগুলো পেতে [[Empty file]] চাপুন। এক্সেলে পূরণ করে CSV UTF-8 হিসেবে সেভ করুন।',
                    ],
                    'import-file' => [
                        'Choose the list and the file, and press Check the file. Nothing is saved yet.',
                        'তালিকা ও ফাইল বেছে [[Check the file]] চাপুন। তখনো কিছু সেভ হয় না।',
                    ],
                    'import-result' => [
                        'Correct the rows with errors in Excel and check again. When no error is left, press Import these rows.',
                        'ভুল সারিগুলো এক্সেলে ঠিক করে আবার যাচাই করুন। ভুল না থাকলে [[Import these rows]] চাপুন।',
                    ],
                ],
            ],
            'settings' => [
                'path' => 'hisab/settings',
                'title' => 'Settings',
                'intro' => [
                    'How receipts look, and which rules entries follow.',
                    'রসিদ কেমন দেখাবে, আর এন্ট্রি কোন নিয়মে চলবে।',
                ],
                'steps' => [
                    'settings-paper' => [
                        'Write the address and phone for receipts and prints, and the names under the signature lines. A report that you designed can be the statement to publish.',
                        'রসিদ ও প্রিন্টের জন্য ঠিকানা ও ফোন, আর সইয়ের লাইনের নিচের নামগুলো লিখুন। নিজের সাজানো রিপোর্টকে প্রকাশের বিবরণী হিসেবে বাছতে পারেন।',
                    ],
                    'settings-rules' => [
                        'Choose which entries need approval, how old an entry may be, and what happens when cash would go below zero. Dues and salaries can count when they are paid, or in the month they are for.',
                        'কোন এন্ট্রির অনুমোদন লাগবে, এন্ট্রি কত পুরোনো হতে পারে, আর নগদ শূন্যের নিচে গেলে কী হবে বাছুন। পাওনা ও বেতন পরিশোধের সময় ধরা যায়, অথবা যে মাসের সেই মাসে।',
                    ],
                    'settings-logo' => [
                        'Choose a small picture for the head of the prints.',
                        'প্রিন্টের ওপরের জন্য ছোট একটি ছবি বাছুন।',
                    ],
                    'settings-save' => [
                        'Press Save.',
                        '[[Save]] চাপুন।',
                    ],
                ],
            ],
            'setup-parties' => [
                'path' => 'hisab/setup/parties',
                'title' => 'Parties',
                'intro' => [
                    'People and firms that you receive from or pay: donors, tenants, customers, suppliers.',
                    'যাদের কাছ থেকে টাকা পান বা যাদের দেন: দাতা, ভাড়াটিয়া, ক্রেতা, সরবরাহকারী।',
                ],
                'steps' => [
                    'setup-form' => [
                        'Give a short code, the name and the type, and press Save.',
                        'ছোট একটি কোড, নাম ও ধরন দিয়ে [[Save]] চাপুন।',
                    ],
                    'setup-list' => [
                        'Press Change in a row to change it. Untick Active to stop using it: nothing is deleted.',
                        'কোনো সারি বদলাতে [[Change]] চাপুন। আর ব্যবহার না করতে [[Active]] থেকে টিক তুলে দিন: কিছুই মুছে যায় না।',
                    ],
                ],
            ],
            'setup-cost-centres' => [
                'path' => 'hisab/setup/cost-centres',
                'title' => 'Cost centres',
                'intro' => [
                    'Departments, projects or branches, to see what each of them costs.',
                    'বিভাগ, প্রকল্প বা শাখা, যাতে কোনটিতে কত খরচ দেখা যায়।',
                ],
                'steps' => [
                    'setup-form' => [
                        'Give a code, a name and a group, such as PROJECT, and press Save.',
                        'কোড, নাম ও একটি গ্রুপ দিন, যেমন PROJECT, তারপর [[Save]] চাপুন।',
                    ],
                    'setup-list' => [
                        'Press Change in a row to change it. Untick Active to stop using it: nothing is deleted.',
                        'কোনো সারি বদলাতে [[Change]] চাপুন। আর ব্যবহার না করতে [[Active]] থেকে টিক তুলে দিন: কিছুই মুছে যায় না।',
                    ],
                ],
            ],
            'setup-money-accounts' => [
                'path' => 'hisab/setup/money-accounts',
                'title' => 'Cash and bank accounts',
                'intro' => [
                    'Every cash box and bank account that you use.',
                    'আপনার প্রতিটি ক্যাশ বাক্স ও ব্যাংক হিসাব।',
                ],
                'steps' => [
                    'setup-form' => [
                        'Give a new ledger code and a name, choose cash or bank, and press Save.',
                        'নতুন লেজার কোড ও নাম দিন, নগদ না ব্যাংক বাছুন, তারপর [[Save]] চাপুন।',
                    ],
                    'setup-list' => [
                        'Press Change in a row to change it. Untick Active to stop using it: nothing is deleted.',
                        'কোনো সারি বদলাতে [[Change]] চাপুন। আর ব্যবহার না করতে [[Active]] থেকে টিক তুলে দিন: কিছুই মুছে যায় না।',
                    ],
                ],
            ],
            'setup-funds' => [
                'path' => 'hisab/setup/funds',
                'title' => 'Funds',
                'intro' => [
                    'Money that is kept apart for a purpose, such as a building fund.',
                    'নির্দিষ্ট উদ্দেশ্যে আলাদা রাখা টাকা, যেমন নির্মাণ তহবিল।',
                ],
                'steps' => [
                    'setup-form' => [
                        'Give a code and a name, and say if the money is for anything or for its purpose only. The first fund is used when nobody chooses one.',
                        'কোড ও নাম দিন, আর টাকা যেকোনো কাজে নাকি শুধু নির্দিষ্ট কাজে লাগবে তা বাছুন। কেউ তহবিল না বাছলে প্রথমটি ব্যবহার হয়।',
                    ],
                    'setup-list' => [
                        'Press Change in a row to change it. Untick Active to stop using it: nothing is deleted.',
                        'কোনো সারি বদলাতে [[Change]] চাপুন। আর ব্যবহার না করতে [[Active]] থেকে টিক তুলে দিন: কিছুই মুছে যায় না।',
                    ],
                ],
            ],
            'setup-heads' => [
                'path' => 'hisab/setup/heads',
                'title' => 'Income and expense heads',
                'intro' => [
                    'The names that people choose when they enter money, such as Rent or Electricity.',
                    'টাকা লেখার সময় যে নামগুলো বাছা হয়, যেমন ভাড়া বা বিদ্যুৎ।',
                ],
                'needs' => [
                    'hisab/accounts' => ['Each head belongs to one of these ledgers.', 'প্রতিটি খাত এই লেজারগুলোর একটির সাথে যুক্ত।'],
                ],
                'steps' => [
                    'setup-heads-chart' => [
                        'To start fast, press this button. It makes a head for every income and expense ledger that has none.',
                        'দ্রুত শুরু করতে এই বাটন চাপুন। যে আয় ও ব্যয়ের লেজারের খাত নেই, তার জন্য খাত তৈরি হয়।',
                    ],
                    'setup-form' => [
                        'Give a name and its ledger. Then choose what the entry form must ask for, and if a receipt is given.',
                        'নাম ও এর লেজার দিন। তারপর এন্ট্রি ফর্মে কী কী চাইবে আর রসিদ হবে কি না বাছুন।',
                    ],
                    'setup-list' => [
                        'Press Change in a row to change it. Untick Active to stop using it: nothing is deleted.',
                        'কোনো সারি বদলাতে [[Change]] চাপুন। আর ব্যবহার না করতে [[Active]] থেকে টিক তুলে দিন: কিছুই মুছে যায় না।',
                    ],
                ],
            ],
            'setup-report-heads' => [
                'path' => 'hisab/setup/report-heads',
                'title' => 'Statement heads',
                'intro' => [
                    'The lines of your monthly statement. Several ledgers can be one line.',
                    'মাসিক বিবরণীর লাইনগুলো। কয়েকটি লেজার মিলে একটি লাইন হতে পারে।',
                ],
                'steps' => [
                    'setup-form' => [
                        'Give a name, choose the side and its ledgers, and press Save. A ledger without a head keeps its own line.',
                        'নাম দিন, দিক ও লেজারগুলো বেছে [[Save]] চাপুন। যে লেজারের খাত নেই সেটি নিজের নামেই দেখায়।',
                    ],
                    'setup-list' => [
                        'Press Change in a row to change it.',
                        'কোনো সারি বদলাতে [[Change]] চাপুন।',
                    ],
                ],
            ],
            'setup-employees' => [
                'path' => 'hisab/setup/employees',
                'title' => 'Employees',
                'intro' => [
                    'Your staff and what they earn.',
                    'আপনার কর্মী ও তাদের বেতন।',
                ],
                'needs' => [
                    'hisab/setup/pay-components' => ['Make the parts of the pay first.', 'আগে বেতনের অংশগুলো তৈরি করুন।'],
                ],
                'steps' => [
                    'setup-form' => [
                        'Fill in the name, designation and pay. When the pay changes, write the day from which the new pay counts.',
                        'নাম, পদবি ও বেতন দিন। বেতন বদলালে নতুন বেতন কোন দিন থেকে চলবে লিখুন।',
                    ],
                    'setup-list' => [
                        'Press Change in a row to change it. Untick Active to stop using it: nothing is deleted.',
                        'কোনো সারি বদলাতে [[Change]] চাপুন। আর ব্যবহার না করতে [[Active]] থেকে টিক তুলে দিন: কিছুই মুছে যায় না।',
                    ],
                ],
            ],
            'setup-pay-components' => [
                'path' => 'hisab/setup/pay-components',
                'title' => 'Pay components',
                'intro' => [
                    'The parts of a salary: basic pay, allowances, deductions.',
                    'বেতনের অংশ: মূল বেতন, ভাতা, কর্তন।',
                ],
                'steps' => [
                    'setup-form' => [
                        'Give a short code, choose earning or deduction, how the amount is found, and its ledger. A formula may use the codes, such as BASIC * 0.1.',
                        'ছোট কোড দিন, আয় না কর্তন, পরিমাণ কীভাবে হবে আর লেজার বাছুন। সূত্রে কোডগুলো ব্যবহার করা যায়, যেমন BASIC * 0.1।',
                    ],
                    'setup-list' => [
                        'Press Change in a row to change it. Untick Active to stop using it: nothing is deleted.',
                        'কোনো সারি বদলাতে [[Change]] চাপুন। আর ব্যবহার না করতে [[Active]] থেকে টিক তুলে দিন: কিছুই মুছে যায় না।',
                    ],
                ],
            ],
            'setup-charge-heads' => [
                'path' => 'hisab/setup/charge-heads',
                'title' => 'Heads of dues',
                'intro' => [
                    'What people owe you every month, such as shop rent or a membership fee.',
                    'মানুষ প্রতি মাসে যা দেয়, যেমন দোকান ভাড়া বা সদস্য চাঁদা।',
                ],
                'needs' => [
                    'hisab/setup/heads' => ['The income heads.', 'আয়ের খাত।'],
                ],
                'steps' => [
                    'setup-form' => [
                        'Give a name and the income head under which the money is received.',
                        'নাম দিন এবং টাকাটা কোন আয়ের খাতে আসবে তা বাছুন।',
                    ],
                    'setup-list' => [
                        'Press Change in a row to change it. Untick Active to stop using it: nothing is deleted.',
                        'কোনো সারি বদলাতে [[Change]] চাপুন। আর ব্যবহার না করতে [[Active]] থেকে টিক তুলে দিন: কিছুই মুছে যায় না।',
                    ],
                ],
            ],
            'setup-plans' => [
                'path' => 'hisab/setup/plans',
                'title' => 'Plans of dues',
                'intro' => [
                    'Who owes how much each month, and from when.',
                    'কে প্রতি মাসে কত দেবেন, আর কবে থেকে।',
                ],
                'needs' => [
                    'hisab/setup/charge-heads' => ['What is owed.', 'কীসের পাওনা।'],
                    'hisab/setup/parties' => ['Who owes it.', 'কে দেবেন।'],
                ],
                'steps' => [
                    'setup-form' => [
                        'Choose the head and the party, write the amount and the first day. When the rent goes up, add a new plan: the old one ends by itself.',
                        'খাত ও পক্ষ বাছুন, পরিমাণ ও প্রথম দিন লিখুন। ভাড়া বাড়লে নতুন পরিকল্পনা যোগ করুন: আগেরটি নিজে থেকেই শেষ হয়।',
                    ],
                    'setup-list' => [
                        'Press Change in a row to change it.',
                        'কোনো সারি বদলাতে [[Change]] চাপুন।',
                    ],
                ],
            ],
            'setup-custom-fields' => [
                'path' => 'hisab/setup/custom-fields',
                'title' => 'Extra fields',
                'intro' => [
                    'Questions of your own on entries or parties, such as a phone number of a witness.',
                    'এন্ট্রি বা পক্ষের ফর্মে আপনার নিজের প্রশ্ন, যেমন সাক্ষীর ফোন নম্বর।',
                ],
                'steps' => [
                    'setup-form' => [
                        'Give a code and a name, choose where it is asked and what kind it is, and press Save.',
                        'কোড ও নাম দিন, কোথায় চাওয়া হবে ও কী ধরনের তা বেছে [[Save]] চাপুন।',
                    ],
                    'setup-list' => [
                        'Press Change in a row to change it. Untick Active to stop using it: nothing is deleted.',
                        'কোনো সারি বদলাতে [[Change]] চাপুন। আর ব্যবহার না করতে [[Active]] থেকে টিক তুলে দিন: কিছুই মুছে যায় না।',
                    ],
                ],
            ],
            'layouts' => [
                'path' => 'hisab/setup/layouts',
                'title' => 'Report designer',
                'intro' => [
                    'Put together reports of your own, from texts, ready reports and sums of ledgers.',
                    'লেখা, তৈরি রিপোর্ট ও লেজারের যোগফল দিয়ে নিজের রিপোর্ট সাজান।',
                ],
                'steps' => [
                    'layouts-new' => [
                        'Give a name, choose what to start with, and press Make a report.',
                        'নাম দিন, কী দিয়ে শুরু করবেন বাছুন, তারপর [[Make a report]] চাপুন।',
                    ],
                    'layouts-list' => [
                        'Press Change to design a report, or Show to read it.',
                        'রিপোর্ট সাজাতে [[Change]] আর দেখতে [[Show]] চাপুন।',
                    ],
                ],
            ],
            'layout-edit' => [
                'path' => 'hisab/setup/layouts/show',
                'title' => 'Report designer',
                'intro' => [
                    'One report and its parts, in the order in which they are printed.',
                    'একটি রিপোর্ট ও তার অংশগুলো, যে ক্রমে প্রিন্ট হবে সেই ক্রমে।',
                ],
                'steps' => [
                    'layout-paper' => [
                        'Change the name, and choose what stands on top of the page. Wide paper suits reports with many columns.',
                        'নাম বদলান, আর পেজের উপরে কী থাকবে বাছুন। অনেক কলামের রিপোর্টের জন্য চওড়া কাগজ ভালো।',
                    ],
                    'layout-show' => [
                        'Press Show the report to see it with real figures.',
                        'আসল হিসাবসহ দেখতে [[Show the report]] চাপুন।',
                    ],
                    'layout-part' => [
                        'Fill in a part and press Save this part. Each part is saved on its own, so save one before you go to the next.',
                        'একটি অংশ পূরণ করে [[Save this part]] চাপুন। প্রতিটি অংশ আলাদা সেভ হয়, তাই পরেরটিতে যাওয়ার আগে সেভ করুন।',
                    ],
                    'layout-move' => [
                        'Press Up or Down to move a part, and Take out to remove it.',
                        'অংশ সরাতে [[Up]] বা [[Down]], আর বাদ দিতে [[Take out]] চাপুন।',
                    ],
                    'layout-add' => [
                        'To add a part, choose its kind and press Add. It comes at the end.',
                        'নতুন অংশের জন্য ধরন বেছে [[Add]] চাপুন। এটি শেষে যোগ হয়।',
                    ],
                ],
            ],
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
                        'একটি স্ট্যাটাস বেছে [[Show]] চাপুন। [[Submitted]] বাছলে অনুমোদনের অপেক্ষায় থাকা ভাউচারগুলো দেখা যায়।',
                    ],
                    'new-voucher' => ['Press New voucher to enter one.', 'নতুন ভাউচার লিখতে [[New voucher]] চাপুন।'],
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
                        'প্রতিটি লাইনে একটি লেজার বেছে [[Debit]] অথবা [[Credit]]-এ টাকার পরিমাণ লিখুন, দুটোতে নয়। খালি লাইন বাদ যায়।',
                    ],
                    'voucher-submit' => [
                        'Check that both columns have the same total, then press Submit for approval.',
                        'দুই কলামের যোগফল সমান কি না দেখে [[Submit for approval]] চাপুন।',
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
                        'সব ঠিক থাকলে [[Approve and post]] চাপুন। ভাউচারটি তার নম্বর পায় এবং এখন থেকে হিসাবে ধরা হয়।',
                    ],
                    'voucher-wait' => ['You entered this voucher, so another user must approve it.', 'ভাউচারটি আপনি লিখেছেন, তাই অন্য একজন ইউজারকে এটি অনুমোদন করতে হবে।'],
                    'voucher-source' => ['This voucher was made on another page. Open that page to cancel it.', 'ভাউচারটি অন্য পেজ থেকে তৈরি হয়েছে। বাতিল করতে সেই পেজ খুলুন।'],
                    'voucher-cancel' => ['If it is wrong, press Cancel voucher and enter a new one.', 'ভুল থাকলে [[Cancel voucher]] চেপে নতুন একটি লিখুন।'],
                    'voucher-reverse' => [
                        'To undo a posted voucher, give a date and a reason and press Reverse. This makes the opposite voucher, which needs approval too.',
                        'পোস্ট হওয়া ভাউচার বাতিল করতে তারিখ ও কারণ লিখে [[Reverse]] চাপুন। এতে একটি উল্টো ভাউচার তৈরি হয়, সেটিরও অনুমোদন লাগে।',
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
                    'accounts-date' => ['Choose a date and press Show to see the balances at the end of that day.', 'কোনো দিনের শেষের ব্যালান্স দেখতে তারিখ বেছে [[Show]] চাপুন।'],
                    'accounts-add' => [
                        'To add a ledger, choose its group, type a new code and a name, and press Add ledger.',
                        'লেজার যোগ করতে এর গ্রুপ বাছুন, নতুন কোড ও নাম লিখুন, তারপর [[Add ledger]] চাপুন।',
                    ],
                    'accounts-name' => ['Press the name of a ledger to see its entries.', 'লেজারের এন্ট্রি দেখতে এর নাম চাপুন।'],
                    'accounts-edit' => [
                        'Press Edit to rename an account, or untick Active to switch it off. An account with a balance cannot be switched off.',
                        'নাম বদলাতে [[Edit]] চাপুন, বন্ধ করতে [[Active]] থেকে টিক তুলে দিন। যে অ্যাকাউন্টে ব্যালান্স আছে তা বন্ধ করা যায় না।',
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
                        'বছর খুলতে ছোট একটি নাম লিখুন, যেমন 2027-28, প্রথম দিনটি বাছুন, তারপর [[Open year]] চাপুন। বছর কোনো মাসের প্রথম দিনে শুরু হতে হবে।',
                    ],
                    'years-state' => [
                        'Choose the state of a period and press Save. With Soft lock or Locked nobody can post into it from these screens. Open allows it again.',
                        'পিরিয়ডের অবস্থা বেছে [[Save]] চাপুন। [[Soft lock]] বা [[Locked]] দিলে এই পেজগুলো থেকে ওই পিরিয়ডে পোস্ট করা যায় না। [[Open]] দিলে আবার করা যায়।',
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
                    'report-party' => ['Choose the party to read.', 'যে পক্ষের হিসাব দেখতে চান তা বাছুন।'],
                    'report-day' => ['Choose the day, then press Show.', 'দিন বেছে [[Show]] চাপুন।'],
                    'report-dates' => ['Choose the first and the last day, then press Show.', 'প্রথম ও শেষ দিন বেছে [[Show]] চাপুন।'],
                    'report-trial-balance' => [
                        'Each ledger shows its opening balance, its movement and its closing balance. Debit is positive, credit is negative. Press a name to see its entries.',
                        'প্রতিটি লেজারের শুরুর ব্যালান্স, লেনদেন ও শেষের ব্যালান্স দেখা যায়। ডেবিট ধনাত্মক, ক্রেডিট ঋণাত্মক। এন্ট্রি দেখতে নাম চাপুন।',
                    ],
                    'report-ledger' => ['Follow the balance from entry to entry. Press a number to open the voucher.', 'একের পর এক এন্ট্রিতে ব্যালান্স দেখুন। ভাউচার খুলতে নম্বর চাপুন।'],
                    'report-day-book' => ['Every posted line, day by day. Press a number to open the voucher.', 'দিন অনুযায়ী পোস্ট হওয়া প্রতিটি লাইন। ভাউচার খুলতে নম্বর চাপুন।'],
                    'report-monthly' => [
                        'The statement of the month under your own heads. Set them under Statement heads.',
                        'আপনার নিজের খাত অনুযায়ী মাসের বিবরণী। খাতগুলো "[[Statement heads]]" পেজে ঠিক করুন।',
                    ],
                    'report-heads' => [
                        'Each head with one column for each month.',
                        'প্রতিটি খাত, প্রতি মাসের জন্য একটি কলামসহ।',
                    ],
                    'report-cash-bank' => [
                        'What came into and went out of each cash and bank account.',
                        'প্রতিটি নগদ ও ব্যাংক হিসাবে কত এসেছে ও গেছে।',
                    ],
                    'report-income-expense' => [
                        'Income, expense and what is left, for each fund if you keep funds.',
                        'আয়, ব্যয় ও উদ্বৃত্ত, তহবিল রাখলে প্রতিটি তহবিলের জন্য আলাদা।',
                    ],
                    'report-position' => [
                        'What you own, what you owe and what is yours on this day.',
                        'এই দিনে আপনার সম্পদ, দেনা ও নিজস্ব অংশ।',
                    ],
                    'report-funds' => [
                        'How much each fund had, received, spent and still has.',
                        'প্রতিটি তহবিলে কত ছিল, এসেছে, খরচ হয়েছে ও আছে।',
                    ],
                    'report-budget' => [
                        'Compare the budget with what really happened. Minus means worse than planned.',
                        'বাজেটের সাথে আসল হিসাব মেলান। ঋণাত্মক মানে পরিকল্পনার চেয়ে খারাপ।',
                    ],
                    'report-party' => [
                        'All entries of one party, with the balance after each.',
                        'একটি পক্ষের সব এন্ট্রি, প্রতিটির পরের ব্যালান্সসহ।',
                    ],
                    'report-dues' => [
                        'Who still owes money on this day.',
                        'এই দিনে কার কাছে এখনো পাওনা আছে।',
                    ],
                    'report-receipts' => [
                        'Every receipt in order. Press a number to print it again.',
                        'সব রসিদ ক্রমানুসারে। আবার প্রিন্ট করতে নম্বর চাপুন।',
                    ],
                    'report-audit' => [
                        'Who changed what, and when. Nobody can edit this list.',
                        'কে কখন কী বদলেছেন। এই তালিকা কেউ বদলাতে পারে না।',
                    ],
                    'report-take' => [
                        'Press Print for a page with your letterhead. Excel and CSV open in a spreadsheet. PDF is there when your developer installed it; else the print window of the browser can save one.',
                        'আপনার নাম-ঠিকানাসহ পেজ পেতে [[Print]] চাপুন। Excel ও CSV স্প্রেডশিটে খোলে। ডেভেলপার ইনস্টল করে থাকলে PDF বোতামও থাকে; না থাকলে ব্রাউজারের প্রিন্ট উইন্ডো থেকে PDF সেভ করা যায়।',
                    ],
                    'report-receipts-payments' => [
                        'Read the cash and bank money you started with, what came in, what went out, and what is left.',
                        'শুরুতে নগদ ও ব্যাংকে কত ছিল, কত এসেছে, কত গেছে আর কত আছে তা দেখুন।',
                    ],
                ],
            ],
            'own-reports' => [
                'path' => 'hisab/reports/own',
                'title' => 'Your own reports',
                'intro' => [
                    'The reports that your company designed.',
                    'আপনার প্রতিষ্ঠানের নিজের সাজানো রিপোর্ট।',
                ],
                'steps' => [
                    'own-list' => [
                        'Press a name to open the report.',
                        'রিপোর্ট খুলতে নাম চাপুন।',
                    ],
                ],
            ],
            'own-report' => [
                'path' => 'hisab/reports/own/show',
                'title' => 'Your own reports',
                'intro' => [
                    'A report that your company designed, between two dates.',
                    'আপনার প্রতিষ্ঠানের সাজানো একটি রিপোর্ট, দুটি তারিখের মধ্যে।',
                ],
                'steps' => [
                    'own-dates' => [
                        'Choose the first and the last day, then press Show.',
                        'প্রথম ও শেষ দিন বেছে [[Show]] চাপুন।',
                    ],
                    'own-take' => [
                        'Press Print for paper. Excel and CSV open in a spreadsheet.',
                        'কাগজের জন্য [[Print]] চাপুন। Excel ও CSV স্প্রেডশিটে খোলে।',
                    ],
                    'own-report' => [
                        'Read the report. To change what it shows, open the Report designer.',
                        'রিপোর্ট পড়ুন। কী দেখাবে তা বদলাতে [[Report designer]] খুলুন।',
                    ],
                ],
            ],
        ];
    }
}
