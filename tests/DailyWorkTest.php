<?php

namespace SuperAdmin\Admin\Hisab\Tests;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use OpenHisab\Ledger;
use SuperAdmin\Admin\Hisab\CurrentCompany;
use SuperAdmin\Admin\Hisab\Format;
use SuperAdmin\Admin\Hisab\Reports;

/** Entries, receipts, dues, payroll, budget, bank, month close, imports and setup, through the screens. */
class DailyWorkTest extends TestCase
{
    private const CASH = '120501';

    private const BANK = '120511';

    private int $company;

    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);
        $app['config']->set('hisab.public.enabled', true);
    }

    private function begin(array $options = []): void
    {
        $this->travelTo(now()->setDate(2026, 9, 10));
        Gate::define('hisab', fn () => true);
        $this->company = $this->company('ACME', $options);
        $this->actingAs($this->user(1));
    }

    /** A crash leaves no errors in the session, so no request of these tests may end in one. */
    public function call($method, $uri, $parameters = [], $cookies = [], $files = [], $server = [], $content = null)
    {
        $response = parent::call($method, $uri, $parameters, $cookies, $files, $server, $content);
        $this->assertLessThan(500, $response->getStatusCode(), $method.' '.$uri.': '.(isset($response->exception) ? $response->exception->getMessage().' in '.$response->exception->getFile().':'.$response->exception->getLine() : ''));

        return $response;
    }

    private function idOf(string $code, string $table = 'account'): int
    {
        return (int) $this->t($table)->where('company_id', $this->company)->where('code', $code)->value('id');
    }

    private function balance(string $code): string
    {
        return $this->books($this->company, fn (Ledger $l) => $l->ledger($this->company, $code, '2026-07-01', '2027-06-30')['closing']);
    }

    private function sound(): void
    {
        $this->assertSame([], $this->books($this->company, fn (Ledger $l) => array_filter($l->integrityChecks($this->company))));
    }

    /** Save a row of a setup list and return its id. */
    private function setUpRow(string $page, array $values, string $table): int
    {
        $this->post('/hisab/setup/'.$page, $values)->assertSessionHasNoErrors()->assertRedirect();

        return (int) $this->t($table)->max($table === 'employee' ? 'party_id' : 'id');
    }

    private function ledger(string $class): object
    {
        return $this->t('account')->where('company_id', $this->company)->where('class', $class)->where('is_group', false)->where('is_control', false)->where('allow_manual', true)
            ->where('cost_centre_rule', '<>', 'REQUIRED')->where('sub_type', $class === 'INCOME' ? 'REVENUE' : 'EXPENSE')->orderBy('code')->first();
    }

    private function newHead(string $kind, array $more = []): int
    {
        return $this->setUpRow('heads', $more + ['code' => 'H-'.$kind, 'name' => ucfirst(strtolower($kind)).' head', 'kind' => $kind, 'account_id' => $this->ledger($kind)->id, 'party_rule' => 'OPTIONAL',
            'cost_centre_rule' => 'NONE', 'bill_month_rule' => 'NONE', 'issues_receipt' => $kind === 'INCOME' ? '1' : null, 'is_active' => '1'], 'entry_template');
    }

    private function newParty(string $code = 'P1'): int
    {
        return $this->setUpRow('parties', ['code' => $code, 'name' => 'Karim '.$code, 'party_type' => 'CUSTOMER', 'phone' => '0171', 'is_active' => '1'], 'party');
    }

    private function entry(array $data): array
    {
        return $data + ['submission_id' => (string) Str::uuid(), 'kind' => 'INCOME', 'date' => '2026-09-05', 'amount' => '1,500.50', 'money_account_id' => $this->idOf(self::CASH)];
    }

    /** Enter as user 1 and approve as user 2. */
    private function enter(array $data): int
    {
        $this->actingAs($this->user(1))->post('/hisab/entries', $this->entry($data) + ['accepted' => '1'])->assertSessionHasNoErrors()->assertRedirect();
        $id = (int) $this->t('entry')->max('id');
        if ($this->t('entry')->where('id', $id)->value('status') === 'SUBMITTED') {
            $this->actingAs($this->user(2))->post("/hisab/approvals/entries/{$id}/approve")->assertSessionHasNoErrors();
            $this->actingAs($this->user(1));
        }

        return $id;
    }

    public function test_an_entry_is_approved_gives_a_receipt_and_can_be_corrected(): void
    {
        $this->begin();
        $head = $this->newHead('INCOME');
        $party = $this->newParty();
        $this->get("/hisab/entries/create?kind=INCOME&head={$head}")->assertOk()->assertSee('Save entry')->assertSee('Karim P1');
        $data = $this->entry(['template_id' => $head, 'party_id' => $party, 'narration' => 'Rent <b>']);
        $this->post('/hisab/entries', $data)->assertSessionHasNoErrors();
        // A double click sends the form twice.
        $this->post('/hisab/entries', $data)->assertSessionHasNoErrors();
        $this->assertSame(1, $this->t('entry')->count());
        $id = $this->t('entry')->value('id');

        $this->post("/hisab/approvals/entries/{$id}/approve")->assertSessionHasErrors();
        $this->actingAs($this->user(2))->get('/hisab/approvals')->assertSee('Rent &lt;b&gt;', false);
        $this->post("/hisab/approvals/entries/{$id}/return", ['text' => 'Wrong amount'])->assertSessionHasNoErrors();
        $this->post("/hisab/approvals/entries/{$id}/approve")->assertSessionHasErrors();

        $this->actingAs($this->user(1))->get("/hisab/entries/{$id}/edit")->assertOk()->assertSee('Wrong amount')->assertSee('1500.50');
        $this->put("/hisab/entries/{$id}", ['amount' => '1600'] + $data)->assertSessionHasNoErrors();
        $this->actingAs($this->user(2))->post("/hisab/approvals/entries/{$id}/approve")->assertSessionHasNoErrors();
        $this->assertSame('1600.00', $this->balance(self::CASH));

        $receipt = $this->t('receipt')->first();
        $this->assertSame('MR/2627/00001', $receipt->receipt_no);
        $this->get("/hisab/receipts/{$receipt->id}")->assertOk()->assertSee('1,600.00')->assertSee('One Thousand Six Hundred')->assertSee($receipt->verify_key);
        auth()->logout();
        $this->get("/hisab/public/{$this->company}/receipt/{$receipt->verify_key}")->assertOk()->assertSee('This receipt is real')->assertDontSee('Karim');

        // Its voucher cannot be reversed behind its back.
        $this->actingAs($this->user(2));
        $voucher = $this->t('entry')->value('journal_entry_id');
        $this->get("/hisab/vouchers/{$voucher}")->assertSee('Open the page that made this voucher');
        $this->post("/hisab/vouchers/{$voucher}/reverse", ['date' => '2026-09-10', 'reason' => 'x'])->assertSessionHasErrors();

        $this->post("/hisab/approvals/entries/{$id}/cancel", ['text' => 'Twice'])->assertSessionHasNoErrors();
        $this->assertSame('0.00', $this->balance(self::CASH));
        $this->get("/hisab/public/{$this->company}/receipt/{$receipt->verify_key}")->assertSee('This receipt is cancelled.');
        $this->get("/hisab/entries/create?replaces={$id}")->assertOk()->assertSee('1600.00');
        $new = $this->enter(['template_id' => $head, 'party_id' => $party, 'amount' => '1700', 'replaces_id' => $id]);
        $this->assertSame('MR/2627/00002', $this->t('receipt')->where('id', $receipt->id)->value('replaced_by_no'));
        $this->get("/hisab/entries/{$id}")->assertSee("entries/{$new}")->assertSee('Corrected by');
        $this->get('/hisab/entries?q=MR/2627/00002&status=POSTED')->assertOk()->assertSee('MR/2627/00002')->assertDontSee('MR/2627/00001');
        $this->sound();
    }

    public function test_entries_warn_and_carry_files(): void
    {
        $this->begin(['--single-user' => true]);
        Storage::fake('local');
        $head = $this->newHead('EXPENSE', ['needs_file' => '1', 'duplicate_check' => '1', 'approval_from' => '5000']);
        $data = $this->entry(['kind' => 'EXPENSE', 'template_id' => $head, 'amount' => '৭০০']);
        $file = fn (string $name = 'bill.pdf', string $text = "%PDF-1.4\n%%EOF") => UploadedFile::fake()->createWithContent($name, $text);

        $this->post('/hisab/entries', $data)->assertSessionHasErrors();
        $this->post('/hisab/entries', $data + ['files' => [$file('shell.php', '<?php echo 1;')]])->assertSessionHasErrors();
        $this->from('/hisab/entries/create?kind=EXPENSE')->post('/hisab/entries', $data + ['files' => [$file()]])->assertSessionHas('hisab_warnings');
        $this->assertSame(0, $this->t('entry')->count());
        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->get('/hisab/entries/create')->assertSee('I have checked it');

        $this->post('/hisab/entries', $data + ['files' => [$file()], 'accepted' => '1'])->assertSessionHasNoErrors();
        $entry = $this->t('entry')->first();
        $this->assertSame('POSTED', $entry->status);
        $this->assertSame('-700.00', $this->balance(self::CASH));
        $attached = $this->t('attachment')->value('id');
        $this->get("/hisab/entries/{$entry->id}/files/{$attached}")->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff')->assertHeader('Content-Disposition', 'attachment; filename=bill.pdf');

        $this->post('/hisab/entries', ['submission_id' => (string) Str::uuid(), 'files' => [$file()]] + $data)->assertSessionHas('hisab_warnings', fn ($w) => isset($w['DUPLICATE'], $w['NEGATIVE_CASH']));
        // Above the limit of its head an entry waits, even here.
        $this->post('/hisab/entries', ['submission_id' => (string) Str::uuid(), 'amount' => '5000', 'files' => [$file()], 'accepted' => '1'] + $data)->assertSessionHasNoErrors();
        $this->assertSame('SUBMITTED', $this->t('entry')->orderByDesc('id')->value('status'));
        $this->delete('/hisab/entries/'.$this->t('entry')->max('id'))->assertSessionHasNoErrors();

        foreach ([['amount' => '0'], ['amount' => '-5'], ['amount' => 'x'], ['date' => '2030-01-01'], ['money_account_id' => $this->ledger('INCOME')->id], ['template_id' => 99999]] as $bad) {
            $this->post('/hisab/entries', $bad + ['submission_id' => (string) Str::uuid(), 'files' => [$file()], 'accepted' => '1'] + $data)->assertSessionHasErrors();
        }
        $this->put('/hisab/settings', $this->settings(['negative_cash' => 'BLOCK', 'backdate_days' => '3']))->assertSessionHasNoErrors();
        $this->post('/hisab/entries', ['submission_id' => (string) Str::uuid(), 'date' => '2026-09-09', 'files' => [$file()], 'accepted' => '1'] + $data)->assertSessionHasErrors();
        $this->post('/hisab/entries', ['submission_id' => (string) Str::uuid(), 'kind' => 'INCOME', 'template_id' => $this->newHead('INCOME')] + $data)->assertSessionHasErrors();
        $this->assertSame(2, $this->t('entry')->count());
        $this->sound();
    }

    private function settings(array $more = []): array
    {
        return $more + ['address' => 'Dhaka', 'phone' => '02', 'signatures' => 'Cashier, Secretary', 'grouping' => 'SOUTH_ASIAN', 'digits' => 'LATN', 'entry_approval' => 'TEMPLATE', 'self_approval' => '1',
            'backdate_days' => '0', 'duplicate_days' => '3', 'negative_cash' => 'WARN', 'payroll_mode' => 'CASH', 'dues_mode' => 'CASH', 'statement_layout' => '0'];
    }

    public function test_a_nonprofit_keeps_funds(): void
    {
        $this->begin(['--nonprofit' => true]);
        $this->post('/hisab/setup/heads/from-chart')->assertSessionHasNoErrors();
        $income = $this->t('entry_template')->where('kind', 'INCOME')->where('cost_centre_rule', '<>', 'REQUIRED')->first();
        $this->assertNotNull($income);
        $expense = $this->t('entry_template')->where('kind', 'EXPENSE')->where('cost_centre_rule', '<>', 'REQUIRED')->value('id');
        $fund = $this->setUpRow('funds', ['code' => 'BUILD', 'name' => 'Building', 'restriction' => 'RESTRICTED', 'is_active' => '1'], 'fund');
        $money = $this->t('account')->whereIn('sub_type', ['CASH', 'BANK'])->where('is_group', false)->where('is_active', true)->orderBy('code')->pluck('id');

        $this->enter(['template_id' => $income->id, 'money_account_id' => $money[0], 'amount' => '1000']);
        $this->enter(['kind' => 'FUND_TRANSFER', 'fund_id' => $this->idOf('GEN', 'fund'), 'to_fund_id' => $fund, 'amount' => '300', 'money_account_id' => null]);
        $this->enter(['kind' => 'EXPENSE', 'template_id' => $expense, 'money_account_id' => $money[0], 'fund_id' => $fund, 'amount' => '120']);
        $this->enter(['kind' => 'TRANSFER', 'money_account_id' => $money[0], 'to_money_account_id' => $money[1], 'amount' => '50']);
        $this->post('/hisab/entries', $this->entry(['kind' => 'EXPENSE', 'template_id' => $expense, 'money_account_id' => $money[0], 'fund_id' => $fund, 'amount' => '190']))
            ->assertSessionHas('hisab_warnings', fn ($w) => isset($w['FUND']));

        $balances = array_column($this->books($this->company, fn (Ledger $l) => $l->fundBalances($this->company, '2026-09-30')), 'balance', 'code');
        $this->assertSame(['700.00', '180.00'], [$balances['GEN'], $balances['BUILD']]);
        $this->get('/hisab/reports/funds')->assertSee('180.00')->assertSee('Building');
        $this->get('/hisab/reports/income-expense')->assertSee('880.00');
        $this->get('/hisab/overview')->assertSee('880.00')->assertSee('700.00');
        $this->post('/hisab/setup/funds', ['id' => $fund, 'name' => 'Building'])->assertSessionHasErrors();
        $this->sound();
    }

    public function test_dues_are_made_paid_waived_and_reopened(): void
    {
        $this->begin();
        $income = $this->newHead('INCOME', ['bill_month_rule' => 'OPTIONAL']);
        $party = $this->newParty();
        $head = $this->setUpRow('charge-heads', ['code' => 'RENT', 'name' => 'Shop rent', 'template_id' => $income, 'due_day' => '7', 'is_active' => '1'], 'charge_head');
        $this->setUpRow('plans', ['head_id' => $head, 'party_id' => $party, 'amount' => '500', 'effective_from' => '2026-07-01'], 'charge_plan');
        $this->setUpRow('plans', ['head_id' => $head, 'party_id' => $party, 'amount' => '600', 'effective_from' => '2026-09-01'], 'charge_plan');
        foreach (['2026-08', '2026-09', '2026-09'] as $month) {
            $this->post('/hisab/dues', ['month' => $month])->assertSessionHasNoErrors();
        }
        $this->post('/hisab/dues', ['month' => '2026-13'])->assertSessionHasErrors();
        $this->assertSame([500.0, 600.0], $this->t('charge_demand')->orderBy('month')->pluck('amount')->map(fn ($a) => (float) $a)->all());
        $this->get('/hisab/dues')->assertSee('Shop rent')->assertSee('2026-09-07');

        $entry = $this->enter(['template_id' => $income, 'party_id' => $party, 'amount' => '700']);
        $status = fn () => $this->t('charge_demand')->orderBy('month')->pluck('status')->all();
        $this->assertSame(['PAID', 'PARTIAL'], $status());
        $second = $this->t('charge_demand')->max('id');
        $this->get('/hisab/reports/dues')->assertSee('400.00');
        $this->post("/hisab/dues/{$second}/waive", ['amount' => '401', 'reason' => 'x'])->assertSessionHasErrors();
        $this->post("/hisab/dues/{$second}/waive", ['amount' => '100', 'reason' => 'Poor'])->assertSessionHasNoErrors();
        $this->post("/hisab/dues/{$second}/cancel")->assertSessionHasErrors();

        $this->actingAs($this->user(2))->post("/hisab/approvals/entries/{$entry}/cancel", ['text' => 'Bounced'])->assertSessionHasNoErrors();
        $this->assertSame(['OPEN', 'PARTIAL'], $status());
        $this->post("/hisab/dues/{$second}/cancel")->assertSessionHasNoErrors();
        $this->enter(['template_id' => $income, 'party_id' => $party, 'amount' => '500']);
        $this->assertSame(['PAID', 'CANCELLED'], $status());
        $this->get("/hisab/reports/party?party={$party}")->assertOk();
    }

    public function test_dues_can_be_income_of_their_own_month(): void
    {
        $this->begin();
        $income = $this->newHead('INCOME', ['bill_month_rule' => 'OPTIONAL']);
        $ledger = $this->ledger('INCOME')->code;
        $party = $this->newParty();
        $head = $this->setUpRow('charge-heads', ['code' => 'RENT', 'name' => 'Shop rent', 'template_id' => $income, 'due_day' => '7', 'is_active' => '1'], 'charge_head');
        $this->setUpRow('plans', ['head_id' => $head, 'party_id' => $party, 'amount' => '500', 'effective_from' => '2026-07-01'], 'charge_plan');
        // July is from before the change of the setting: it stays income when it is paid.
        $this->post('/hisab/dues', ['month' => '2026-07'])->assertSessionHasNoErrors();
        $this->put('/hisab/settings', $this->settings(['dues_mode' => 'ACCRUE']))->assertSessionHasNoErrors();
        $this->assertSame('0.00', $this->balance($ledger));
        foreach (['2026-08', '2026-09', '2026-09'] as $month) {
            $this->post('/hisab/dues', ['month' => $month])->assertSessionHasNoErrors();
        }
        $this->assertSame(['-1000.00', '1000.00'], [$this->balance($ledger), $this->balance('120201')]);
        $this->assertSame(2, $this->t('demand_voucher')->count());

        // July 500 as income, August 500 and 200 of September off the debt.
        $entry = $this->enter(['template_id' => $income, 'party_id' => $party, 'amount' => '1200']);
        $this->assertSame(['-1500.00', '300.00', '1200.00'], [$this->balance($ledger), $this->balance('120201'), $this->balance(self::CASH)]);
        $september = (int) $this->t('charge_demand')->max('id');
        $this->get('/hisab/dues?status=ALL')->assertOk()->assertSee('JV/2627/0000');

        $this->post("/hisab/dues/{$september}/waive", ['amount' => '100', 'reason' => 'Poor'])->assertSessionHasNoErrors();
        $this->assertSame(['-1400.00', '200.00'], [$this->balance($ledger), $this->balance('120201')]);

        // Paid in advance: a debt of ours, until the due of October takes it.
        $advance = $this->enter(['template_id' => $income, 'party_id' => $party, 'amount' => '800']);
        $this->assertSame(['-1400.00', '-600.00'], [$this->balance($ledger), $this->balance('120201')]);
        $this->post('/hisab/dues', ['month' => '2026-10'])->assertSessionHasNoErrors();
        $this->assertSame('PAID', $this->t('charge_demand')->where('month', '2026-10')->value('status'));
        $this->assertSame(['-1900.00', '-100.00'], [$this->balance($ledger), $this->balance('120201')]);
        $this->post('/hisab/dues', ['month' => '2026-11'])->assertSessionHasNoErrors();
        $november = $this->t('charge_demand')->where('month', '2026-11')->first();
        $this->assertSame(['PARTIAL', 100.0], [$november->status, (float) $november->paid]);

        // The money bounces: everything it paid is owed again.
        $this->actingAs($this->user(2))->post("/hisab/approvals/entries/{$advance}/cancel", ['text' => 'Bounced'])->assertSessionHasNoErrors();
        $this->assertSame(['-2400.00', '1200.00'], [$this->balance($ledger), $this->balance('120201')]);
        $this->assertSame('OPEN', $this->t('charge_demand')->where('month', '2026-10')->value('status'));
        $this->post("/hisab/dues/{$november->id}/cancel")->assertSessionHasNoErrors();
        $this->post("/hisab/dues/{$november->id}/cancel")->assertSessionHasNoErrors();
        $this->assertSame(['-1900.00', '700.00'], [$this->balance($ledger), $this->balance('120201')]);
        // What the dues say is open is what the ledger says is owed.
        $this->get('/hisab/reports/dues?to=2026-12-31')->assertSee('700.00');

        $voucher = $this->t('demand_voucher')->min('journal_entry_id');
        $this->get("/hisab/vouchers/{$voucher}")->assertOk()->assertSee('Open the page that made this voucher');
        $this->post("/hisab/vouchers/{$voucher}/reverse", ['date' => '2026-09-10', 'reason' => 'x'])->assertSessionHasErrors();
        $this->post("/hisab/approvals/entries/{$entry}/cancel", ['text' => 'Bounced'])->assertSessionHasNoErrors();
        $this->assertSame(['-1400.00', '1400.00', '0.00'], [$this->balance($ledger), $this->balance('120201'), $this->balance(self::CASH)]);

        // A party without a receivable ledger of its type uses the common one.
        $vendor = $this->setUpRow('parties', ['code' => 'V1', 'name' => 'Vendor', 'party_type' => 'VENDOR', 'is_active' => '1'], 'party');
        $this->setUpRow('plans', ['head_id' => $head, 'party_id' => $vendor, 'amount' => '70', 'effective_from' => '2026-09-01'], 'charge_plan');
        $this->post('/hisab/dues', ['month' => '2026-09'])->assertSessionHasNoErrors();
        $this->assertSame('70.00', $this->balance('120203'));
        $this->sound();
    }

    public function test_payroll_from_draft_to_payment(): void
    {
        foreach (['CASH', 'ACCRUE'] as $mode) {
            if ($mode === 'CASH') {
                $this->begin();
                $expense = $this->ledger('EXPENSE')->id;
                $debt = $this->t('account')->where('class', 'LIABILITY')->where('is_group', false)->where('is_control', false)->orderBy('code')->value('id');
                foreach ([['BASIC', 'EARNING', 'FIXED', $expense, []], ['HOUSE', 'EARNING', 'PERCENT', $expense, ['base_code' => 'BASIC', 'rate' => '50']],
                    ['BONUS', 'EARNING', 'FORMULA', $expense, ['formula' => 'BASIC * 0.1']], ['FINE', 'DEDUCTION', 'ONE_OFF', $debt, []]] as $i => [$code, $kind, $calc, $account, $more]) {
                    $this->setUpRow('pay-components', $more + ['code' => $code, 'name' => $code, 'kind' => $kind, 'calc' => $calc, 'account_id' => $account, 'sort' => $i, 'is_active' => '1'], 'pay_component');
                }
                $this->post('/hisab/setup/pay-components', ['code' => 'BAD', 'name' => 'Bad', 'kind' => 'EARNING', 'calc' => 'FORMULA', 'formula' => 'phpinfo()', 'account_id' => $expense])->assertSessionHasErrors();
                $basic = $this->idOf('BASIC', 'pay_component');
                $this->setUpRow('employees', ['code' => 'E1', 'name' => 'Imam', 'designation' => 'Imam', 'payment_mode' => 'CASH', 'pay_'.$basic => '10000', 'pay_from' => '2026-07-01', 'is_active' => '1'], 'employee');
                $this->get('/hisab/setup/employees?edit='.$this->t('employee')->value('party_id'))->assertSee('10000.00');
            } else {
                $this->put('/hisab/settings', $this->settings(['payroll_mode' => $mode, 'self_approval' => null, 'entry_approval' => 'ALL']))->assertSessionHasNoErrors();
            }
            $this->actingAs($this->user(1))->post('/hisab/payroll', ['month' => $mode === 'CASH' ? '2026-07' : '2026-08'])->assertSessionHasNoErrors();
            $run = $this->t('payroll_run')->max('id');
            $line = $this->t('payroll_line')->where('run_id', $run)->value('id');
            $fine = $this->idOf('FINE', 'pay_component');
            $this->put("/hisab/payroll/{$run}", ['amounts' => [$line => [$basic => '10000', $fine => '99999']]])->assertSessionHasErrors();
            $this->put("/hisab/payroll/{$run}", ['amounts' => [$line => [$basic => '10000', $fine => '200']]])->assertSessionHasNoErrors();
            $this->get("/hisab/payroll/{$run}")->assertOk()->assertSee('15,800.00');
            $this->post("/hisab/payroll/{$run}/submit")->assertSessionHasNoErrors();
            $this->post("/hisab/approvals/payroll/{$run}/approve")->assertSessionHasErrors();
            $this->actingAs($this->user(2))->post("/hisab/approvals/payroll/{$run}/approve")->assertSessionHasNoErrors();
            $this->get("/hisab/payroll/{$run}")->assertOk();
            $pay = ['date' => '2026-09-01', 'money_account_id' => $this->idOf(self::BANK), 'instrument_no' => '77'];
            if ($mode === 'ACCRUE') {
                $this->post("/hisab/payroll/{$run}/pay", $pay)->assertSessionHasErrors();
                $this->post("/hisab/payroll/{$run}/book")->assertSessionHasNoErrors();
                $this->assertSame('-15800.00', $this->balance('220601'));
            }
            $this->post("/hisab/payroll/{$run}/pay", $pay)->assertSessionHasNoErrors();
            $this->get("/hisab/payroll/{$run}?print=1")->assertOk()->assertSee('Signature');
        }
        $this->assertSame('0.00', $this->balance('220601'));
        $this->assertSame('-31600.00', $this->balance(self::BANK));
        $this->post("/hisab/approvals/payroll/{$run}/cancel", ['text' => 'Wrong'])->assertSessionHasNoErrors();
        $this->assertSame('-15800.00', $this->balance(self::BANK));
        $this->get('/hisab/payroll')->assertSee('2026-08');
        $this->sound();
    }

    public function test_budget_warns_when_it_is_spent(): void
    {
        $this->begin();
        $head = $this->newHead('EXPENSE');
        $account = $this->ledger('EXPENSE')->id;
        $year = $this->t('fiscal_year')->value('id');
        $this->get("/hisab/budget?year={$year}&account={$account}")->assertOk()->assertSee('2027-06');
        $this->post('/hisab/budget', ['year' => $year, 'account' => $account, 'amounts' => [0 => '1200', 3 => '5']])->assertSessionHasErrors();
        $this->post('/hisab/budget', ['year' => $year, 'account' => $account, 'amounts' => [0 => '1200', 3 => null]])->assertSessionHasNoErrors();
        $this->post("/hisab/approvals/budget/{$year}")->assertSessionHasErrors();
        $this->actingAs($this->user(2))->post("/hisab/approvals/budget/{$year}")->assertSessionHasNoErrors();
        $this->enter(['kind' => 'EXPENSE', 'template_id' => $head, 'amount' => '1000']);
        $this->post('/hisab/entries', $this->entry(['kind' => 'EXPENSE', 'template_id' => $head, 'amount' => '201']))->assertSessionHas('hisab_warnings', fn ($w) => isset($w['OVER_BUDGET']));
        $this->get('/hisab/reports/budget?from=2026-07-01&to=2026-09-30')->assertSee('300.00')->assertSee('-700.00');
    }

    public function test_bank_reconciliation(): void
    {
        $this->begin();
        $income = $this->newHead('INCOME');
        $this->enter(['template_id' => $income, 'money_account_id' => $this->idOf(self::BANK), 'amount' => '1000']);
        $this->enter(['template_id' => $income, 'money_account_id' => $this->idOf(self::BANK), 'amount' => '200']);
        $this->post('/hisab/bank', ['account_id' => $this->idOf(self::CASH), 'date' => '2026-09-10', 'balance' => '1'])->assertSessionHasErrors();
        $this->post('/hisab/bank', ['account_id' => $this->idOf(self::BANK), 'date' => '2026-09-10', 'balance' => '1000'])->assertSessionHasNoErrors();
        $r = $this->t('bank_reconciliation')->value('id');
        $lines = $this->t('journal_line')->where('account_id', $this->idOf(self::BANK))->orderBy('id')->pluck('id');
        $this->put("/hisab/bank/{$r}", ['balance' => '900', 'lines' => [$lines[0]], 'finish' => '1'])->assertSessionHasErrors();
        $this->put("/hisab/bank/{$r}", ['balance' => '1000', 'lines' => [$lines[0]], 'finish' => '1'])->assertSessionHasNoErrors();
        $this->get("/hisab/bank/{$r}")->assertOk()->assertSee('200.00')->assertDontSee('Save and finish');
        $this->get("/hisab/bank/{$r}?print=1")->assertOk();

        // The next one shows only what is still open.
        $this->post('/hisab/bank', ['account_id' => $this->idOf(self::BANK), 'date' => '2026-09-30', 'balance' => '-5'])->assertSessionHasNoErrors();
        $next = $this->t('bank_reconciliation')->max('id');
        $this->get("/hisab/bank/{$next}")->assertSee('-5.00')->assertSee('name="lines[]" value="'.$lines[1].'"', false)->assertDontSee('name="lines[]" value="'.$lines[0].'"', false);
        $this->delete("/hisab/bank/{$next}")->assertSessionHasNoErrors();
        $this->delete("/hisab/bank/{$r}")->assertSessionHasErrors();
    }

    public function test_a_month_is_closed_published_and_reopened(): void
    {
        $this->begin();
        $income = $this->newHead('INCOME');
        $entry = $this->enter(['template_id' => $income, 'date' => '2026-08-05', 'amount' => '1234567']);
        $this->setUpRow('report-heads', ['code' => 'GIFTS', 'name' => 'Gifts and rent', 'side' => 'RECEIPT', 'accounts' => [$this->ledger('INCOME')->id]], 'report_head');
        $at = '/hisab/close/2026-08/';
        $this->get('/hisab/close?month=2026-08')->assertOk();
        $this->post($at.'finish')->assertSessionHasErrors();
        $this->post('/hisab/approvals/close/2026-08/publish')->assertSessionHasErrors();
        $this->post($at.'cash', ['counted' => '1234567'])->assertSessionHasNoErrors();
        $this->post($at.'compared', ['receipts' => '1234567', 'payments' => '1', 'closing' => '1234567'])->assertSessionHasNoErrors();
        foreach (['bank', 'warnings', 'checks', 'finish'] as $step) {
            $this->post($at.$step)->assertSessionHasNoErrors();
        }
        $this->assertSame('SOFT_LOCK', $this->t('fiscal_period')->where('period_no', 2)->value('status'));
        $this->post('/hisab/entries', $this->entry(['template_id' => $income, 'date' => '2026-08-06']))->assertSessionHasErrors();
        $this->post('/hisab/approvals/close/2026-08/lock')->assertSessionHasErrors();
        $this->post('/hisab/approvals/close/2026-08/approve', ['text' => 'Meeting 5'])->assertSessionHasNoErrors();
        $this->post('/hisab/approvals/close/2026-08/lock')->assertSessionHasNoErrors();
        $this->get('/hisab/close?month=2026-08')->assertOk()->assertSee('Meeting 5')->assertSee('Different');

        $this->post('/hisab/approvals/close/2026-08/publish')->assertSessionHasNoErrors();
        $code = $this->t('published_statement')->value('code');
        auth()->logout();
        $this->get("/hisab/public/{$this->company}/{$code}")->assertOk()->assertSee('Gifts and rent')->assertSee('12,34,567.00')->assertHeader('X-Robots-Tag', 'noindex');
        $this->get("/hisab/public/{$this->company}/".str_repeat('a', 24))->assertNotFound();
        $this->get('/hisab/public/999/'.$code)->assertNotFound();

        $this->actingAs($this->user(2))->post('/hisab/approvals/close/2026-08/withdraw')->assertSessionHasNoErrors();
        $this->get("/hisab/public/{$this->company}/{$code}")->assertNotFound();
        $this->post('/hisab/approvals/close/2026-08/reopen')->assertSessionHasErrors();
        $this->post('/hisab/approvals/close/2026-08/reopen', ['text' => 'Mistake'])->assertSessionHasNoErrors();
        $this->post("/hisab/approvals/entries/{$entry}/cancel", ['text' => 'Mistake'])->assertSessionHasNoErrors();
        $this->assertSame('2026-08-05', substr((string) $this->t('journal_entry')->max('voucher_date'), 0, 10));
        $this->sound();
    }

    public function test_opening_balances_and_imports(): void
    {
        $this->begin();
        $send = fn (string $kind, string $csv) => $this->post('/hisab/import', ['kind' => $kind, 'file' => UploadedFile::fake()->createWithContent('x.csv', $csv)]);
        $commit = fn (string $kind, string $csv) => $this->post('/hisab/import/commit', ['kind' => $kind, 'csv' => base64_encode($csv)]);

        $this->get('/hisab/import?template=parties')->assertOk()->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
        $bad = "code,name,type\nP1,Karim,CUSTOMER\nP1,Rahim,NOBODY\n";
        $send('parties', $bad)->assertOk()->assertSee('with errors')->assertSee('NOBODY')->assertDontSee('name="csv"', false);
        $commit('parties', $bad)->assertSessionHasErrors();
        $this->assertSame(0, $this->t('party')->count());
        $send('parties', 'nonsense')->assertSessionHasErrors();
        $good = "\u{FEFF}code;name;type;phone\nP1;করিম;CUSTOMER;017\nP2;\"Rahim; Ltd\";VENDOR;\n";
        $send('parties', $good)->assertOk()->assertSee('name="csv"', false);
        $commit('parties', $good)->assertSessionHasNoErrors();
        $commit('parties', $good)->assertSessionHasNoErrors();
        $this->assertSame(['করিম', 'Rahim; Ltd'], $this->t('party')->orderBy('code')->pluck('name')->all());

        $receivable = $this->t('account')->where('is_control', true)->where('party_type', 'CUSTOMER')->where('is_group', false)->orderBy('code')->value('code');
        $this->post('/hisab/opening', ['date' => '2026-07-01', 'rows' => [['code' => self::CASH, 'credit' => '5']]])->assertSessionHasErrors();
        $this->post('/hisab/opening', ['date' => '2026-07-01', 'rows' => [['code' => $receivable, 'debit' => '5']]])->assertSessionHasErrors();
        $this->post('/hisab/opening', ['date' => '2026-07-01', 'rows' => [['code' => self::CASH, 'debit' => '5000'], ['code' => self::BANK, 'debit' => null], ['code' => $receivable, 'debit' => '250', 'party' => 'P1']]])
            ->assertSessionHasNoErrors();
        $id = $this->t('journal_entry')->max('id');
        $this->actingAs($this->user(2))->post("/hisab/vouchers/{$id}/approve")->assertSessionHasNoErrors();
        $this->assertSame('5000.00', $this->balance(self::CASH));
        $this->get('/hisab/opening')->assertSee('entered already');
        $this->get('/hisab/reports/position?to=2026-09-01')->assertSee('5,250.00');
        $commit('opening', "code,debit,credit\n".self::CASH.",1,\n")->assertSessionHasErrors();

        $this->setUpRow('pay-components', ['code' => 'BASIC', 'name' => 'Basic', 'kind' => 'EARNING', 'calc' => 'FIXED', 'account_id' => $this->ledger('EXPENSE')->id, 'is_active' => '1'], 'pay_component');
        $commit('staff', "code,name,designation,join_date,basic\nE1,Imam,Imam,01/07/2026,\"9,000\"\n")->assertSessionHasNoErrors();
        $this->assertSame(9000.0, (float) $this->t('pay_structure')->value('amount'));
        $this->sound();
    }

    public function test_settings_and_extra_fields(): void
    {
        $this->begin();
        $png = UploadedFile::fake()->createWithContent('logo.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='));
        $this->put('/hisab/settings', $this->settings(['logo' => $png, 'digits' => 'BENG']))->assertSessionHasNoErrors();
        // A real upload, because a faked one is what its name says.
        $svg = tempnam(sys_get_temp_dir(), 'logo');
        file_put_contents($svg, '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"/>');
        $this->put('/hisab/settings', $this->settings(['logo' => new UploadedFile($svg, 'logo.png', 'image/png', null, true)]))->assertSessionHasErrors();
        unlink($svg);
        $this->put('/hisab/settings', $this->settings(['digits' => 'ROMAN']))->assertSessionHasErrors();
        $this->get('/hisab/settings')->assertSee('data:image/png;base64,')->assertSee('Cashier, Secretary');
        $this->books($this->company, function () {
            $this->assertSame('১২,৩৪,৫৬৭.৮৯', Format::money('1234567.89'));
            $this->assertSame('-১,২৩৪.০০', Format::money('-1234'));
        });
        $this->get('/hisab/reports/trial-balance?print=1')->assertOk()->assertSee('Dhaka')->assertSee('Secretary')->assertSee('data:image/png;base64,');
        $log = implode('', $this->t('audit_log')->where('entity', 'setting')->pluck('after_json')->all());
        $this->assertStringContainsString('sha256:', $log);
        $this->assertStringNotContainsString('base64', $log);

        $this->setUpRow('custom-fields', ['code' => 'colour', 'label' => 'Colour', 'entity' => 'ENTRY', 'type' => 'SELECT', 'options' => 'Red, Blue', 'is_required' => '1', 'is_active' => '1'], 'custom_field');
        $income = $this->newHead('INCOME');
        $this->get("/hisab/entries/create?head={$income}")->assertSee('Colour')->assertSee('Blue');
        $this->post('/hisab/entries', $this->entry(['template_id' => $income]))->assertSessionHasErrors();
        $this->post('/hisab/entries', $this->entry(['template_id' => $income, 'custom' => ['colour' => 'Green']]))->assertSessionHasErrors();
        $this->post('/hisab/entries', $this->entry(['template_id' => $income, 'custom' => ['colour' => 'Blue']]))->assertSessionHasNoErrors();
        $this->get('/hisab/entries/'.$this->t('entry')->max('id'))->assertSee('Blue');
    }

    public function test_setup_lists_can_be_filled_and_changed(): void
    {
        $this->begin();
        $party = $this->newParty();
        $this->post('/hisab/setup/parties', ['code' => 'P1', 'name' => 'Again', 'party_type' => 'CUSTOMER'])->assertSessionHasErrors();
        $this->post('/hisab/setup/parties', ['code' => 'P 2', 'name' => 'x', 'party_type' => 'CUSTOMER'])->assertSessionHasErrors();
        $this->post('/hisab/setup/parties', ['code' => 'P3', 'name' => 'x', 'party_type' => 'NOBODY'])->assertSessionHasErrors();
        $this->get("/hisab/setup/parties?edit={$party}")->assertOk()->assertSee('Back to adding');
        // The code and the type stay, whatever is sent.
        $this->post('/hisab/setup/parties', ['id' => $party, 'code' => 'ZZ', 'party_type' => 'SUPPLIER', 'name' => 'Karim & Sons', 'phone' => '999'])->assertSessionHasNoErrors();
        $row = $this->t('party')->find($party);
        $this->assertSame(['P1', 'CUSTOMER', 'Karim & Sons', 0], [$row->code, $row->party_type, $row->name, (int) $row->is_active]);

        $this->setUpRow('cost-centres', ['code' => 'PRJ1', 'name' => 'School', 'group' => 'PROJECT', 'is_active' => '1'], 'cost_centre');
        $till = $this->setUpRow('money-accounts', ['code' => '120588', 'name' => 'Second till', 'sub_type' => 'CASH', 'custodian' => 'Rahim', 'is_active' => '1'], 'account');
        $this->get('/hisab/setup/money-accounts')->assertSee('Second till')->assertSee('Rahim');
        $this->get('/hisab/entries/create?kind=TRANSFER')->assertSee('Second till');
        $this->post('/hisab/setup/money-accounts', ['id' => $till, 'name' => 'Old till'])->assertSessionHasNoErrors();
        $this->get('/hisab/entries/create?kind=TRANSFER')->assertDontSee('Old till');

        $heads = ['code' => 'A', 'name' => 'A', 'side' => 'PAYMENT', 'accounts' => [$this->ledger('EXPENSE')->id]];
        $this->setUpRow('report-heads', $heads, 'report_head');
        $this->post('/hisab/setup/report-heads', ['code' => 'B'] + $heads)->assertSessionHasErrors();
        $this->post('/hisab/setup/funds', ['code' => 'F', 'name' => 'F', 'restriction' => 'RESTRICTED'])->assertSessionHasErrors();
        $this->assertSame(0, $this->t('fund')->count());
    }

    public function test_every_report_opens_prints_and_exports(): void
    {
        $this->begin(['--single-user' => true]);
        $party = $this->newParty();
        $income = $this->newHead('INCOME', ['name' => '=cmd()']);
        $this->enter(['template_id' => $income, 'party_id' => $party, 'amount' => '800', 'narration' => '=1+1']);
        $this->enter(['kind' => 'EXPENSE', 'template_id' => $this->newHead('EXPENSE'), 'amount' => '300']);
        foreach (Reports::ALL as $name => $about) {
            $this->get("/hisab/reports/{$name}?print=1")->assertOk()->assertSee('<h1>ACME Ltd</h1>', false);
            $csv = $this->get("/hisab/reports/{$name}?export=csv");
            $csv->assertOk()->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
            $this->assertDoesNotMatchRegularExpression('/(^|,)"?=/m', $csv->getContent(), $name);
        }
        $this->get('/hisab/reports/income-expense')->assertSee('500.00');
        $this->get('/hisab/reports/heads?from=2026-07-01&to=2026-09-30')->assertSee('2026-09')->assertSee('800.00');
        $this->get('/hisab/reports/heads?from=2025-07-01&to=2026-09-30')->assertOk()->assertSee('at most twelve months');
        $this->get('/hisab/reports/day-book?from=2026-09-30&to=2026-09-01')->assertOk()->assertSee('after the last day');
        $this->get('/hisab/reports/receipts')->assertSee('MR/2627/00001');
        $this->get('/hisab/reports/audit?from=2020-01-01&to=2100-01-01')->assertSee('entry_template');
    }

    public function test_a_company_designs_its_own_report(): void
    {
        $this->begin();
        $income = $this->newHead('INCOME');
        $ledger = $this->ledger('INCOME');
        $this->enter(['template_id' => $income, 'date' => '2026-08-05', 'amount' => '1000']);
        $this->enter(['template_id' => $income, 'date' => '2026-09-05', 'amount' => '1500']);
        $this->enter(['kind' => 'EXPENSE', 'template_id' => $this->newHead('EXPENSE'), 'amount' => '400']);
        $this->post('/hisab/setup/layouts', ['name' => 'Ours <b>', 'from' => 'statement'])->assertSessionHasNoErrors();
        $id = (int) $this->t('report_layout')->max('id');
        $at = "/hisab/setup/layouts/{$id}";
        $blocks = fn () => json_decode($this->t('report_layout')->where('id', $id)->value('blocks'), true);
        $this->get($at)->assertOk()->assertSee('Save this part');
        $show = "/hisab/reports/own/{$id}?from=2026-09-01&to=2026-09-30";
        $this->get($show)->assertOk()->assertSee('September 2026')->assertSee('1,500.00')->assertSee('One Thousand Five Hundred')->assertSee('Ours &lt;b&gt;', false);

        $this->post($at.'/blocks', ['type' => 'figures'])->assertSessionHasNoErrors();
        $part = $at.'/blocks/'.$blocks()[4]['id'];
        $lines = [
            ['label' => 'Income', 'what' => 'MOVE', 'of' => '4'], ['label' => ''], ['label' => 'Spent', 'what' => 'MOVE', 'of' => substr($this->ledger('EXPENSE')->code, 0, 1)],
            ['label' => 'Left', 'what' => 'FORMULA', 'of' => 'L1 - L2', 'bold' => '1'], ['label' => 'Cash', 'what' => 'CLOSING', 'of' => '1205'], ['label' => 'Received', 'what' => 'RECEIPTS', 'of' => $ledger->code],
        ];
        $this->post($part, ['action' => 'save', 'title' => 'Our lines', 'periods' => ['THIS', 'BEFORE', 'LAST_YEAR', 'YEAR'], 'lines' => $lines])->assertSessionHasNoErrors();
        $this->books($this->company, function () use ($id) {
            $layouts = app(\SuperAdmin\Admin\Hisab\Layouts::class);
            $table = collect($layouts->document($layouts->find($id), '2026-09-01', '2026-09-30')['blocks'])->firstWhere('title', 'Our lines')['table'];
            $this->assertSame([
                ['Income', '1500.00', '1000.00', '0.00', '2500.00'], ['Spent', '400.00', '0.00', '0.00', '400.00'], ['Left', '1100.00', '1000.00', '0.00', '2100.00'],
                ['Cash', '2100.00', '1000.00', '0.00', '2100.00'], ['Received', '1500.00', '1000.00', '0.00', '2500.00'],
            ], array_column($table['rows'], 'cells'));
            $this->assertSame('2026-08-01 – 2026-08-31', $table['columns'][2]['label']);
        });
        // Mistakes are refused and change nothing.
        foreach ([['what' => 'FORMULA', 'of' => 'L1 + L9'], ['what' => 'FORMULA', 'of' => 'phpinfo()'], ['what' => 'MOVE', 'of' => '9999'], ['what' => 'MOVE', 'of' => '4%'], ['what' => 'MOVE', 'of' => '']] as $wrong) {
            $this->post($part, ['action' => 'save', 'lines' => [$lines[0], ['label' => 'x'] + $wrong]])->assertSessionHasErrors();
        }
        $this->post($at.'/blocks/'.$blocks()[0]['id'], ['action' => 'save', 'text' => '{password}'])->assertSessionHasErrors();
        $this->assertCount(5, $blocks()[4]['lines']);

        $this->post($at.'/blocks', ['type' => 'report'])->assertSessionHasNoErrors();
        $report = $at.'/blocks/'.$blocks()[5]['id'];
        $this->post($report, ['action' => 'save', 'report' => 'ledger'])->assertSessionHasErrors();
        $this->post($report, ['action' => 'save', 'report' => 'trial-balance', 'title' => 'Balances'])->assertSessionHasNoErrors();
        $this->post($report, ['action' => 'up'])->assertSessionHasNoErrors();
        $this->assertSame('report', $blocks()[4]['type']);
        $this->post($at.'/blocks', ['type' => 'break'])->assertSessionHasNoErrors();
        $this->post($at.'/blocks/'.$blocks()[0]['id'], ['action' => 'delete'])->assertSessionHasNoErrors();
        $this->assertCount(6, $blocks());
        $this->put($at, ['name' => 'Ours', 'landscape' => '1'])->assertSessionHasNoErrors();
        $this->get($show.'&print=1')->assertOk()->assertSee('Our lines')->assertDontSee('<h1>', false);
        $this->get($show.'&export=csv')->assertOk()->assertSee('Our lines')->assertSee('1100.00');
        $this->assertStringContainsString('<v>1100.00</v>', $this->sheet($this->get($show.'&export=xlsx')->assertOk()->getContent()));
        $this->get('/hisab/reports/own')->assertSee('Ours');

        // The statement that is published.
        $this->put('/hisab/settings', $this->settings(['statement_layout' => $id + 7]))->assertSessionHasErrors();
        $this->put('/hisab/settings', $this->settings(['statement_layout' => $id]))->assertSessionHasNoErrors();
        $this->delete($at)->assertSessionHasErrors();
        $this->books($this->company, fn (Ledger $l) => $l->lockPeriod($this->company, $this->t('fiscal_year')->value('code'), 2, 'SOFT_LOCK', 'x'));
        $this->post('/hisab/approvals/close/2026-08/publish')->assertSessionHasNoErrors();
        $this->get('/hisab/close?month=2026-08')->assertOk()->assertSee("reports/own/{$id}");
        $code = $this->t('published_statement')->value('code');
        $this->put('/hisab/settings', $this->settings())->assertSessionHasNoErrors();
        $this->delete($at)->assertSessionHasNoErrors();
        $this->get($at)->assertNotFound();
        $this->get("/hisab/public/{$this->company}/{$code}?pdf=1")->assertOk()->assertSee('Our lines')->assertSee('1,000.00')->assertDontSee('pdf=1');
    }

    /** The text of the first sheet of an Excel file. */
    private function sheet(string $file): string
    {
        $path = tempnam(sys_get_temp_dir(), 'xlsx');
        file_put_contents($path, $file);
        $zip = new \ZipArchive;
        $this->assertTrue($zip->open($path, \ZipArchive::CHECKCONS));
        $names = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $names[] = $zip->getNameIndex($i);
            $this->assertNotFalse(simplexml_load_string($zip->getFromIndex($i)), end($names));
        }
        $this->assertContains('[Content_Types].xml', $names);
        $sheet = $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();
        unlink($path);

        return $sheet;
    }

    public function test_excel_pdf_and_qr(): void
    {
        $this->begin();
        $income = $this->newHead('INCOME', ['name' => '=cmd() & "Co" <দোকান>']);
        $this->enter(['template_id' => $income, 'party_id' => $this->newParty(), 'amount' => '1234567.5', 'narration' => '=1+1']);
        $sheet = $this->sheet($this->get('/hisab/reports/trial-balance?export=xlsx')->assertOk()->getContent());
        $this->assertStringContainsString('<v>1234567.50</v>', $sheet);
        $sheet = $this->sheet($this->get('/hisab/reports/day-book?export=xlsx')->getContent());
        $this->assertStringContainsString('=1+1</t>', $sheet);
        $this->assertStringNotContainsString('<f>', $sheet);

        $receipt = $this->t('receipt')->first();
        $page = $this->get("/hisab/receipts/{$receipt->id}")->assertOk()->assertSee('pdf=1')->getContent();
        $this->assertSame(1, preg_match('/src="data:image\/svg\+xml;base64,([^"]+)"/', $page, $m));
        $this->assertNotFalse($svg = simplexml_load_string(base64_decode($m[1])));
        $this->assertGreaterThan(30, (int) $svg['width']);
        config(['hisab.public.enabled' => false]);
        $this->get("/hisab/receipts/{$receipt->id}")->assertOk()->assertDontSee('data:image/svg', false);
        config(['hisab.public.enabled' => true]);

        $this->assertTrue(\SuperAdmin\Admin\Hisab\Pdf::available());
        foreach (["receipts/{$receipt->id}", 'reports/trial-balance', 'reports/budget'] as $page) {
            $pdf = $this->get("/hisab/{$page}?pdf=1")->assertOk()->assertHeader('Content-Type', 'application/pdf')->getContent();
            $this->assertStringStartsWith('%PDF-', $pdf);
        }
    }

    public function test_companies_do_not_see_each_others_work(): void
    {
        $this->begin();
        $income = $this->newHead('INCOME');
        $entry = $this->enter(['template_id' => $income]);
        $party = $this->newParty();
        $receipt = $this->t('receipt')->first();
        $other = $this->company('B');
        CurrentCompany::resolveUsing(fn () => $other);
        foreach (["entries/{$entry}", "receipts/{$receipt->id}", "setup/parties?edit={$party}", 'payroll/1', 'bank/1'] as $page) {
            $this->get('/hisab/'.$page)->assertNotFound();
        }
        $this->actingAs($this->user(2))->post("/hisab/approvals/entries/{$entry}/cancel", ['text' => 'x'])->assertNotFound();
        $this->post('/hisab/entries', $this->entry(['template_id' => $income]))->assertSessionHasErrors();
        $this->post('/hisab/setup/parties', ['id' => $party, 'name' => 'Stolen'])->assertNotFound();
        $this->get('/hisab/entries')->assertSee('No entries yet.');
        $this->get("/hisab/public/{$other}/receipt/{$receipt->verify_key}")->assertNotFound();
    }

    public function test_postgresql_itself_keeps_companies_apart(): void
    {
        $this->begin();
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Only PostgreSQL has row-level security.');
        }
        $other = $this->company('B');
        CurrentCompany::resolveUsing(fn () => $this->company);
        // The role of an application that does not own the tables.
        DB::statement('SET ROLE hisab_app');
        $head = $this->books($this->company, fn () => $this->newHead('INCOME'));
        $this->post('/hisab/entries', $this->entry(['template_id' => $head, 'money_account_id' => $this->books($this->company, fn () => $this->idOf(self::CASH))]))->assertSessionHasNoErrors();
        $this->get('/hisab/overview')->assertOk();
        $this->post('/hisab/setup/layouts', ['name' => 'Ours', 'from' => 'empty'])->assertSessionHasNoErrors();
        foreach (['entry', 'entry_template', 'setting', 'receipt', 'report_layout'] as $table) {
            $this->assertSame(0, $this->books($other, fn () => $this->t($table)->count()), $table);
        }
        $this->assertSame(1, $this->books($this->company, fn () => $this->t('entry')->count()));
        DB::statement('RESET ROLE');
    }

    public function test_every_text_has_a_bangla_translation(): void
    {
        $known = json_decode(file_get_contents(__DIR__.'/../lang/bn.json'), true);
        $this->assertIsArray($known);
        $missing = array_diff(self::texts(), array_keys($known));
        $this->assertSame([], array_values($missing));
        foreach ($known as $english => $bangla) {
            preg_match_all('/:[a-z]+/', $english, $a);
            preg_match_all('/:[a-z]+/', $bangla, $b);
            sort($a[0]);
            sort($b[0]);
            $this->assertSame($a[0], $b[0], $english);
        }
    }

    /** The texts in the code and views, and the lists of names that are translated where they are shown. */
    public static function texts(): array
    {
        $texts = [];
        $files = array_merge(glob(__DIR__.'/../src/*.php'), glob(__DIR__.'/../src/Http/*.php'), glob(__DIR__.'/../resources/views/*.php'));
        foreach ($files as $file) {
            $code = file_get_contents($file);
            preg_match_all("/__\\('((?:[^'\\\\]|\\\\.)+)'/", $code, $m);
            $texts = array_merge($texts, array_map('stripslashes', $m[1]));
            if (basename($file) === 'Manuals.php') {
                preg_match_all('/\[\[(.+?)\]\]/', $code, $m);
                $texts = array_merge($texts, array_filter($m[1], fn ($t) => preg_match('/^[A-Z]/', $t)));
            }
            if (basename($file) === 'Setup.php' || basename($file) === 'SettingController.php') {
                preg_match_all("/=> \\['([A-Z][^']+)', '/", $code, $m);
                $texts = array_merge($texts, $m[1]);
                preg_match_all("/'[A-Z_]+' => '([^']+)'/", $code, $m);
                $texts = array_merge($texts, array_filter($m[1], fn ($t) => ! preg_match('/^BS\\.|^[\\d,.]+$|^[০-৯]+$/u', $t)));
            }
        }
        foreach (\SuperAdmin\Admin\Hisab\Screens::menu() as $group => $menu) {
            $texts = array_merge($texts, [$group], array_column($menu['items'], 0));
        }
        $texts = array_merge($texts, array_values(\SuperAdmin\Admin\Hisab\Entries::KINDS), array_values(\SuperAdmin\Admin\Hisab\Layouts::BLOCKS), array_values(\SuperAdmin\Admin\Hisab\Layouts::STYLES),
            array_values(\SuperAdmin\Admin\Hisab\Layouts::FIGURES), array_values(\SuperAdmin\Admin\Hisab\Layouts::PERIODS), array_values(\SuperAdmin\Admin\Hisab\CustomFields::TYPES), array_values(\SuperAdmin\Admin\Hisab\Imports::KINDS),
            ['Submitted', 'Returned', 'Posted', 'Reversed', 'Cancelled', 'Draft', 'Approved', 'Accrued', 'Paid', 'Finished', 'Open', 'Partial', 'Waived', 'Party', 'Cost centre', 'Fund', 'Another user must approve this.',
                'The month of this date is closed.', 'No fiscal year covers this date.', 'Choose a fund.', 'This fund may not be used for this ledger.', 'Choose a cost centre.', 'Choose a party of the right type.',
                'A ledger of this entry is switched off.', 'This is reversed already.', 'Opening balances can be entered once, in the first fiscal year.']);

        return array_values(array_unique($texts));
    }
}
