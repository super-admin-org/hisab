<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use OpenHisab\Support\Db as Books;

/**
 * The tables behind entries, receipts, dues, payroll, budgets, bank reconciliation and month close. They refer to the
 * accounting tables and are named like them. On PostgreSQL they get the same row-level security: every table has a
 * company_id.
 */
return new class extends Migration
{
    private const MARK = 'super-admin-org/hisab';

    /** In the order they are made. */
    private const TABLES = [
        'setting', 'custom_field', 'party_detail', 'money_detail', 'entry_template', 'entry', 'attachment', 'doc_sequence', 'receipt',
        'report_head', 'report_head_account', 'month_close', 'published_statement', 'employee', 'pay_component', 'pay_structure',
        'payroll_run', 'payroll_line', 'payroll_amount', 'charge_head', 'charge_plan', 'charge_demand', 'demand_allocation',
        'budget', 'budget_line', 'bank_reconciliation', 'bank_cleared',
    ];

    public function getConnection()
    {
        return config('hisab.connection');
    }

    public function up(): void
    {
        $books = Books::on(DB::connection($this->getConnection()));
        // Like the tables they refer to, these outlive migrate:fresh, which empties only the search path.
        if ($books->isPostgres() && $books->connection->selectOne("SELECT to_regclass('acc.bank_cleared') AS found")->found !== null) {
            return;
        }
        $books->schema(fn () => $this->tables($books));
        if ($books->isPostgres()) {
            foreach (self::TABLES as $table) {
                $books->connection->unprepared("ALTER TABLE acc.{$table} ENABLE ROW LEVEL SECURITY;
                    CREATE POLICY company_isolation ON acc.{$table} USING (company_id = app.current_company())
                      WITH CHECK (company_id = app.current_company());
                    GRANT SELECT, INSERT, UPDATE, DELETE ON acc.{$table} TO hisab_app;");
            }
            $books->connection->unprepared("COMMENT ON TABLE acc.bank_cleared IS '".self::MARK."'");
            $books->connection->unprepared('GRANT USAGE, SELECT ON ALL SEQUENCES IN SCHEMA acc TO hisab_app;');
        }
    }

    private function tables(Books $books): void
    {
        $create = function (string $table, Closure $columns) use ($books) {
            $books->create($table, function (Blueprint $t) use ($columns, $books) {
                $t->foreignId('company_id')->constrained($books->name('company'));
                $columns($t);
            });
        };
        $ref = fn (Blueprint $t, string $column, string $table) => $t->foreignId($column)->constrained($books->name($table));
        $maybe = fn (Blueprint $t, string $column, string $table) => $t->foreignId($column)->nullable()->constrained($books->name($table));

        // Settings and details -------------------------------------------------------------------------------------
        $create('setting', function (Blueprint $t) {
            $t->string('name', 40);
            $t->longText('value')->nullable();
            $t->primary(['company_id', 'name']);
        });
        $create('custom_field', function (Blueprint $t) {
            $t->id();
            $t->string('entity', 10);
            $t->string('code', 40);
            $t->string('label', 100);
            $t->string('type', 10);
            $t->string('options', 1000)->nullable();
            $t->boolean('is_required')->default(false);
            $t->boolean('is_active')->default(true);
            $t->integer('sort')->default(100);
            $t->unique(['company_id', 'entity', 'code']);
        });
        $create('party_detail', function (Blueprint $t) use ($ref) {
            $ref($t, 'party_id', 'party');
            $t->string('phone', 30)->nullable();
            $t->string('email', 150)->nullable();
            $t->string('address', 300)->nullable();
            $t->longText('custom_values')->nullable();
            $t->primary('party_id');
        });
        $create('money_detail', function (Blueprint $t) use ($ref) {
            $ref($t, 'account_id', 'account');
            $t->string('bank_name', 120)->nullable();
            $t->string('branch', 120)->nullable();
            $t->string('account_no', 40)->nullable();
            $t->string('custodian', 120)->nullable();
            $t->primary('account_id');
        });

        // Entries --------------------------------------------------------------------------------------------------
        $create('entry_template', function (Blueprint $t) use ($ref, $maybe) {
            $t->id();
            $t->string('code', 30);
            $t->string('name', 150);
            $t->string('kind', 7);
            $ref($t, 'account_id', 'account');
            $maybe($t, 'money_account_id', 'account');
            $maybe($t, 'fund_id', 'fund');
            $t->string('party_rule', 8)->default('OPTIONAL');
            $t->string('party_type', 15)->nullable();
            $t->string('cost_centre_rule', 8)->default('NONE');
            $t->string('bill_month_rule', 8)->default('NONE');
            $t->boolean('needs_narration')->default(false);
            $t->boolean('needs_file')->default(false);
            $t->boolean('duplicate_check')->default(false);
            $t->boolean('issues_receipt')->default(false);
            $t->string('receipt_prefix', 6)->nullable();
            $t->decimal('approval_from', 19, 4)->nullable();
            $t->integer('sort')->default(100);
            $t->boolean('is_active')->default(true);
            $t->unique(['company_id', 'code']);
        });
        $create('entry', function (Blueprint $t) use ($maybe) {
            $t->id();
            $t->string('submission_id', 40);
            $t->string('kind', 13);
            $t->date('entry_date');
            $maybe($t, 'template_id', 'entry_template');
            $maybe($t, 'money_account_id', 'account');
            $maybe($t, 'to_money_account_id', 'account');
            $maybe($t, 'fund_id', 'fund');
            $maybe($t, 'to_fund_id', 'fund');
            $maybe($t, 'party_id', 'party');
            $maybe($t, 'cost_centre_id', 'cost_centre');
            $t->string('bill_month', 7)->nullable();
            $t->decimal('amount', 19, 4);
            $t->string('instrument_no', 30)->nullable();
            $t->string('reference', 60)->nullable();
            $t->string('narration', 300);
            $t->longText('custom_values')->nullable();
            $t->longText('warnings')->nullable();
            $t->string('status', 10);
            $maybe($t, 'journal_entry_id', 'journal_entry');
            $t->string('voucher_no', 30)->nullable();
            $maybe($t, 'replaces_id', 'entry');
            $t->string('created_by', 100);
            $t->dateTime('created_at_utc');
            $t->string('approved_by', 100)->nullable();
            $t->dateTime('approved_at_utc')->nullable();
            $t->string('return_comment', 300)->nullable();
            $t->string('reversal_no', 30)->nullable();
            $t->string('reversed_by', 100)->nullable();
            $t->string('reverse_reason', 300)->nullable();
            $t->unique(['company_id', 'submission_id']);
            $t->index(['company_id', 'entry_date']);
            $t->index(['company_id', 'status']);
        });
        $create('attachment', function (Blueprint $t) use ($ref) {
            $t->id();
            $ref($t, 'entry_id', 'entry');
            $t->string('path', 255);
            $t->string('name', 200);
            $t->string('mime', 100);
            $t->bigInteger('size');
            $t->string('uploaded_by', 100);
        });
        $create('doc_sequence', function (Blueprint $t) use ($ref) {
            $t->string('prefix', 6);
            $ref($t, 'fiscal_year_id', 'fiscal_year');
            $t->bigInteger('next_value');
            $t->primary(['company_id', 'prefix', 'fiscal_year_id'], 'hisab_doc_sequence_primary');
        });
        $create('receipt', function (Blueprint $t) use ($ref) {
            $t->id();
            $ref($t, 'entry_id', 'entry');
            $t->string('receipt_no', 30);
            $t->date('receipt_date');
            $t->decimal('amount', 19, 4);
            $t->string('received_from', 200)->nullable();
            $t->string('purpose', 300);
            $t->string('verify_key', 40)->unique();
            $t->string('status', 10)->default('ISSUED');
            $t->string('cancel_reason', 300)->nullable();
            $t->string('replaced_by_no', 30)->nullable();
            $t->unique(['company_id', 'receipt_no']);
        });

        // Statements and month close -------------------------------------------------------------------------------
        $create('report_head', function (Blueprint $t) {
            $t->id();
            $t->string('code', 30);
            $t->string('name', 150);
            $t->string('side', 7);
            $t->integer('sort')->default(100);
            $t->unique(['company_id', 'code']);
        });
        $create('report_head_account', function (Blueprint $t) use ($ref) {
            $ref($t, 'head_id', 'report_head');
            $ref($t, 'account_id', 'account');
            $t->primary(['head_id', 'account_id'], 'hisab_report_head_account_primary');
        });
        $create('month_close', function (Blueprint $t) {
            $t->id();
            $t->string('month', 7);
            $t->decimal('cash_counted', 19, 4)->nullable();
            $t->decimal('cash_book', 19, 4)->nullable();
            foreach (['cash', 'bank', 'warnings', 'checks', 'approved'] as $step) {
                $t->string($step.'_by', 100)->nullable();
                $t->dateTime($step.'_at')->nullable();
            }
            $t->integer('findings')->nullable();
            $t->string('approved_note', 300)->nullable();
            $t->longText('compared')->nullable();
            $t->dateTime('reopened_at')->nullable();
            $t->unique(['company_id', 'month']);
        });
        $create('published_statement', function (Blueprint $t) {
            $t->id();
            $t->string('month', 7);
            $t->integer('version');
            $t->string('code', 40)->unique();
            $t->longText('snapshot');
            $t->boolean('is_current')->default(true);
            $t->string('published_by', 100);
            $t->dateTime('published_at');
            $t->unique(['company_id', 'month', 'version']);
        });

        // Payroll --------------------------------------------------------------------------------------------------
        $create('employee', function (Blueprint $t) use ($ref) {
            $ref($t, 'party_id', 'party');
            $t->string('designation', 100);
            $t->date('join_date')->nullable();
            $t->date('leave_date')->nullable();
            $t->string('payment_mode', 10)->default('CASH');
            $t->string('account_no', 40)->nullable();
            $t->integer('sort')->default(100);
            $t->primary('party_id');
        });
        $create('pay_component', function (Blueprint $t) use ($ref) {
            $t->id();
            $t->string('code', 20);
            $t->string('name', 100);
            $t->string('kind', 9);
            $t->string('calc', 8);
            $t->string('base_code', 20)->nullable();
            $t->decimal('rate', 9, 4)->nullable();
            $t->string('formula', 300)->nullable();
            $ref($t, 'account_id', 'account');
            $t->integer('sort')->default(100);
            $t->boolean('is_active')->default(true);
            $t->unique(['company_id', 'code']);
        });
        $create('pay_structure', function (Blueprint $t) use ($ref) {
            $t->id();
            $ref($t, 'party_id', 'party');
            $ref($t, 'component_id', 'pay_component');
            $t->decimal('amount', 19, 4);
            $t->date('effective_from');
            $t->unique(['party_id', 'component_id', 'effective_from'], 'hisab_pay_structure_from');
        });
        $create('payroll_run', function (Blueprint $t) use ($maybe) {
            $t->id();
            $t->string('month', 7);
            $t->smallInteger('run_no');
            $t->string('status', 10);
            $t->string('mode', 10);
            $maybe($t, 'money_account_id', 'account');
            $maybe($t, 'fund_id', 'fund');
            $t->string('prepared_by', 100);
            $t->string('approved_by', 100)->nullable();
            $t->string('return_comment', 300)->nullable();
            $maybe($t, 'accrual_entry_id', 'journal_entry');
            $t->string('accrual_no', 30)->nullable();
            $maybe($t, 'payment_entry_id', 'journal_entry');
            $t->string('payment_no', 30)->nullable();
            $t->date('pay_date')->nullable();
            $t->unique(['company_id', 'month', 'run_no']);
        });
        $create('payroll_line', function (Blueprint $t) use ($ref) {
            $t->id();
            $ref($t, 'run_id', 'payroll_run');
            $ref($t, 'party_id', 'party');
            $t->string('name', 200);
            $t->string('designation', 100);
            $t->integer('sort')->default(100);
            foreach (['gross', 'deductions', 'net'] as $column) {
                $t->decimal($column, 19, 4)->default(0);
            }
            $t->unique(['run_id', 'party_id']);
        });
        $create('payroll_amount', function (Blueprint $t) use ($ref) {
            $ref($t, 'line_id', 'payroll_line');
            $ref($t, 'component_id', 'pay_component');
            $t->decimal('amount', 19, 4);
            $t->primary(['line_id', 'component_id'], 'hisab_payroll_amount_primary');
        });

        // Rent, fees and other dues --------------------------------------------------------------------------------
        $create('charge_head', function (Blueprint $t) use ($ref) {
            $t->id();
            $t->string('code', 30);
            $t->string('name', 150);
            $ref($t, 'template_id', 'entry_template');
            $t->smallInteger('due_day')->nullable();
            $t->boolean('is_active')->default(true);
            $t->unique(['company_id', 'code']);
        });
        $create('charge_plan', function (Blueprint $t) use ($ref) {
            $t->id();
            $ref($t, 'head_id', 'charge_head');
            $ref($t, 'party_id', 'party');
            $t->decimal('amount', 19, 4);
            $t->date('effective_from');
            $t->date('effective_to')->nullable();
            $t->string('note', 200)->nullable();
        });
        $create('charge_demand', function (Blueprint $t) use ($ref) {
            $t->id();
            $ref($t, 'head_id', 'charge_head');
            $ref($t, 'party_id', 'party');
            $t->string('month', 7);
            $t->decimal('amount', 19, 4);
            $t->decimal('waived', 19, 4)->default(0);
            $t->decimal('paid', 19, 4)->default(0);
            $t->date('due_date');
            $t->string('status', 10)->default('OPEN');
            $t->string('waive_reason', 200)->nullable();
            $t->unique(['company_id', 'party_id', 'head_id', 'month'], 'hisab_charge_demand_month');
        });
        $create('demand_allocation', function (Blueprint $t) use ($ref) {
            $ref($t, 'entry_id', 'entry');
            $ref($t, 'demand_id', 'charge_demand');
            $t->decimal('amount', 19, 4);
            $t->primary(['entry_id', 'demand_id'], 'hisab_demand_allocation_primary');
        });

        // Budget and bank ------------------------------------------------------------------------------------------
        $create('budget', function (Blueprint $t) use ($ref) {
            $t->id();
            $ref($t, 'fiscal_year_id', 'fiscal_year');
            $t->string('status', 10)->default('DRAFT');
            $t->string('prepared_by', 100);
            $t->string('approved_by', 100)->nullable();
            $t->unique('fiscal_year_id');
        });
        $create('budget_line', function (Blueprint $t) use ($ref) {
            $ref($t, 'budget_id', 'budget');
            $ref($t, 'account_id', 'account');
            // 0: the whole year; 1 to 12: one month of the fiscal year.
            $t->smallInteger('period_no');
            $t->decimal('amount', 19, 4);
            $t->primary(['budget_id', 'account_id', 'period_no'], 'hisab_budget_line_primary');
        });
        $create('bank_reconciliation', function (Blueprint $t) use ($ref) {
            $t->id();
            $ref($t, 'account_id', 'account');
            $t->date('statement_date');
            $t->decimal('statement_balance', 19, 4);
            $t->string('status', 10)->default('DRAFT');
            $t->string('prepared_by', 100);
            $t->string('finished_by', 100)->nullable();
        });
        $create('bank_cleared', function (Blueprint $t) use ($ref) {
            $ref($t, 'line_id', 'journal_line');
            $ref($t, 'reconciliation_id', 'bank_reconciliation');
            $t->primary('line_id');
        });
    }

    public function down(): void
    {
        $books = Books::on(DB::connection($this->getConnection()));
        // Only what this migration made.
        if ($books->isPostgres() && $books->connection->selectOne("SELECT obj_description(to_regclass('acc.bank_cleared'), 'pg_class') AS mark")->mark !== self::MARK) {
            return;
        }
        $books->schema(function () use ($books) {
            foreach (array_reverse(self::TABLES) as $table) {
                $books->connection->getSchemaBuilder()->dropIfExists($books->name($table));
            }
        });
    }
};
