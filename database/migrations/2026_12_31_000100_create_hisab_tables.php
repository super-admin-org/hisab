<?php

use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use OpenHisab\Support\Db as Books;

/**
 * The accounting tables. PostgreSQL gets them in schema acc from the SQL files of the specification, with row-level
 * security. The other databases get the same tables, named hisab_*, from tables() below: change both together.
 *
 * On PostgreSQL a database that already has them, made by an application that carried its own copy of the core, is
 * left as it is. The comment on schema acc marks the tables this migration made, so a rollback never drops anyone
 * else's books.
 */
return new class extends Migration
{
    private const MARK = 'super-admin-org/hisab';

    public function getConnection()
    {
        return config('hisab.connection');
    }

    public function up(): void
    {
        $db = DB::connection($this->getConnection());
        if ($db->getDriverName() !== 'pgsql') {
            Books::on($db)->schema(fn () => $this->tables($db));

            return;
        }
        if ($db->selectOne("SELECT to_regclass('acc.journal_entry') AS found")->found !== null) {
            return;
        }

        $sql = dirname(__DIR__, 2).'/spec/sql/postgres/';
        foreach (['000_schema.sql', '010_core.sql', '020_posting.sql'] as $file) {
            $db->unprepared(file_get_contents($sql.$file));
        }
        $db->unprepared("COMMENT ON SCHEMA acc IS '".self::MARK."'");
    }

    public function down(): void
    {
        $db = DB::connection($this->getConnection());
        if ($db->getDriverName() !== 'pgsql') {
            foreach (['posting_rule_line', 'posting_rule', 'audit_log', 'bill_allocation', 'journal_line', 'journal_entry', 'business_event',
                'event_type', 'hash_chain_head', 'number_sequence', 'voucher_type', 'fund_account_rule', 'fund', 'party', 'party_type',
                'cost_centre', 'cost_category', 'account', 'fiscal_period', 'fiscal_year', 'exchange_rate', 'company', 'fs_line', 'currency'] as $table) {
                $db->getSchemaBuilder()->dropIfExists('hisab_'.$table);
            }

            return;
        }
        if ($db->selectOne("SELECT obj_description(to_regnamespace('acc'), 'pg_namespace') AS mark")->mark !== self::MARK) {
            return;
        }
        // Schema app may hold tables of the application, so only the function goes. The role belongs to the whole
        // database server and stays.
        $db->unprepared('DROP SCHEMA acc CASCADE; DROP FUNCTION IF EXISTS app.current_company();');
    }

    private function tables(Connection $db): void
    {
        $driver = $db->getDriverName();
        $create = fn (string $table, Closure $columns) => Books::on($db)->create($table, $columns);
        $company = fn (Blueprint $t) => $t->foreignId('company_id')->constrained('hisab_company');

        // Reference data -------------------------------------------------------------------------------------------
        $create('currency', function (Blueprint $t) {
            $t->string('code', 3)->primary();
            $t->string('name', 50);
            $t->smallInteger('minor_units');
        });
        $create('fs_line', function (Blueprint $t) {
            $t->string('code', 30);
            // Before the foreign key that points at it: SQL Server needs that order.
            $t->primary('code');
            $t->string('statement', 4);
            $t->string('parent_code', 30)->nullable();
            $t->string('name', 150);
            $t->integer('sort_order');
            $t->smallInteger('sign');
            $t->string('standard_ref', 40)->nullable();
            $t->foreign('parent_code')->references('code')->on('hisab_fs_line');
        });
        $create('event_type', function (Blueprint $t) {
            $t->string('code', 40)->primary();
            $t->string('module', 20);
            $t->string('description', 200);
            $t->longText('payload_schema')->nullable();
        });

        // Organisation and calendar --------------------------------------------------------------------------------
        $create('company', function (Blueprint $t) {
            $t->id();
            $t->string('code', 20)->unique();
            $t->string('legal_name', 200);
            $t->string('entity_type', 20);
            $t->string('country_code', 2);
            $t->string('localization', 10);
            $t->string('base_currency', 3);
            $t->smallInteger('fy_start_month');
            $t->string('time_zone', 40);
            $t->string('tin', 20)->nullable();
            $t->string('bin', 20)->nullable();
            $t->string('registration_no', 40)->nullable();
            $t->decimal('share_face_value', 19, 4)->nullable();
            $t->boolean('fund_accounting')->default(false);
            $t->date('go_live_date')->nullable();
            $t->dateTime('created_at_utc', 3)->useCurrent();
        });
        $create('exchange_rate', function (Blueprint $t) use ($company) {
            $company($t);
            $t->string('from_ccy', 3);
            $t->date('rate_date');
            $t->string('rate_type', 10);
            $t->decimal('rate', 19, 8);
            $t->primary(['company_id', 'from_ccy', 'rate_date', 'rate_type'], 'hisab_exchange_rate_primary');
            $t->foreign('from_ccy')->references('code')->on('hisab_currency');
        });
        $create('fiscal_year', function (Blueprint $t) use ($company) {
            $t->id();
            $company($t);
            $t->string('code', 10);
            $t->date('start_date');
            $t->date('end_date');
            $t->string('status', 10)->default('OPEN');
            $t->unique(['company_id', 'code']);
        });
        $create('fiscal_period', function (Blueprint $t) {
            $t->id();
            $t->foreignId('fiscal_year_id')->constrained('hisab_fiscal_year');
            $t->smallInteger('period_no');
            $t->date('start_date');
            $t->date('end_date');
            $t->string('status', 10)->default('OPEN');
            $t->string('locked_by', 100)->nullable();
            $t->dateTime('locked_at_utc', 3)->nullable();
            $t->unique(['fiscal_year_id', 'period_no']);
            $t->index(['fiscal_year_id', 'start_date', 'end_date'], 'hisab_fiscal_period_dates');
        });

        // Chart of accounts and dimensions -------------------------------------------------------------------------
        $create('account', function (Blueprint $t) use ($company) {
            $t->id();
            $company($t);
            $t->string('code', 20);
            $t->string('name', 150);
            $t->foreignId('parent_id')->nullable()->constrained('hisab_account');
            $t->boolean('is_group');
            $t->string('class', 10);
            $t->string('normal_side', 1);
            $t->string('sub_type', 30)->nullable();
            $t->boolean('is_control')->default(false);
            $t->string('party_type', 15)->nullable();
            $t->string('fs_line_code', 30)->nullable();
            $t->string('cf_code', 20)->nullable();
            $t->string('currency_code', 3)->nullable();
            $t->string('cost_centre_rule', 10)->default('OPTIONAL');
            $t->string('fund_rule', 10)->default('NONE');
            $t->boolean('allow_manual')->default(true);
            $t->boolean('is_active')->default(true);
            $t->unique(['company_id', 'code']);
            $t->unique(['company_id', 'name']);
            $t->foreign('fs_line_code')->references('code')->on('hisab_fs_line');
            $t->foreign('currency_code')->references('code')->on('hisab_currency');
        });
        $create('cost_category', function (Blueprint $t) use ($company) {
            $t->id();
            $company($t);
            $t->string('code', 20);
            $t->string('name', 100);
            $t->unique(['company_id', 'code']);
        });
        $create('cost_centre', function (Blueprint $t) use ($company) {
            $t->id();
            $company($t);
            $t->foreignId('category_id')->constrained('hisab_cost_category');
            $t->string('code', 30);
            $t->string('name', 150);
            $t->foreignId('parent_id')->nullable()->constrained('hisab_cost_centre');
            $t->boolean('is_active')->default(true);
            $t->unique(['company_id', 'code']);
        });
        $create('party_type', function (Blueprint $t) use ($company) {
            $company($t);
            $t->string('code', 15);
            $t->string('name', 100);
            $t->foreignId('control_account_id')->nullable()->constrained('hisab_account');
            $t->foreignId('advance_account_id')->nullable()->constrained('hisab_account');
            $t->primary(['company_id', 'code']);
        });
        $create('party', function (Blueprint $t) use ($company) {
            $t->id();
            $company($t);
            $t->string('code', 30);
            $t->string('name', 200);
            $t->string('party_type', 15);
            $t->string('tin', 20)->nullable();
            $t->string('bin', 20)->nullable();
            $t->boolean('is_msme')->default(false);
            $t->boolean('is_related')->default(false);
            $t->string('withholding_profile', 20)->nullable();
            $t->foreignId('ic_company_id')->nullable()->constrained('hisab_company');
            $t->integer('payment_terms_days')->nullable();
            $t->boolean('is_active')->default(true);
            $t->unique(['company_id', 'code']);
            $t->foreign(['company_id', 'party_type'])->references(['company_id', 'code'])->on('hisab_party_type');
        });
        $create('fund', function (Blueprint $t) use ($company) {
            $t->id();
            $company($t);
            $t->string('code', 20);
            $t->string('name', 150);
            $t->string('restriction', 12);
            $t->foreignId('balance_account_id')->constrained('hisab_account');
            $t->boolean('is_default')->default(false);
            $t->boolean('is_active')->default(true);
            $t->unique(['company_id', 'code']);
        });
        $create('fund_account_rule', function (Blueprint $t) {
            $t->foreignId('fund_id')->constrained('hisab_fund');
            $t->foreignId('account_id')->constrained('hisab_account');
            $t->primary(['fund_id', 'account_id']);
        });

        // Vouchers and the journal ---------------------------------------------------------------------------------
        $create('voucher_type', function (Blueprint $t) use ($company) {
            $t->id();
            $company($t);
            $t->string('code', 6);
            $t->string('name', 60);
            $t->string('nature', 15);
            $t->string('number_format', 40);
            $t->boolean('requires_approval')->default(true);
            $t->unique(['company_id', 'code']);
        });
        $create('number_sequence', function (Blueprint $t) use ($company) {
            $company($t);
            $t->foreignId('voucher_type_id')->constrained('hisab_voucher_type');
            $t->foreignId('fiscal_year_id')->constrained('hisab_fiscal_year');
            $t->bigInteger('next_value');
            $t->primary(['company_id', 'voucher_type_id', 'fiscal_year_id'], 'hisab_number_sequence_primary');
        });
        $create('hash_chain_head', function (Blueprint $t) {
            $t->unsignedBigInteger('company_id')->primary();
            $t->unsignedBigInteger('last_entry_id')->nullable();
            $t->string('last_hash', 64)->nullable();
            $t->unsignedBigInteger('last_audit_id')->nullable();
            $t->string('last_audit_hash', 64)->nullable();
            $t->foreign('company_id')->references('id')->on('hisab_company');
        });
        $create('business_event', function (Blueprint $t) use ($company, $driver) {
            $t->id();
            $company($t);
            $t->string('event_type_code', 40);
            // "a1" and "A1" are different keys, also where the database ignores case by default.
            $key = $t->string('idempotency_key', 80);
            match ($driver) {
                'mysql', 'mariadb' => $key->collation('utf8mb4_bin'),
                'sqlsrv' => $key->collation('Latin1_General_BIN2'),
                default => null,
            };
            $t->longText('payload');
            $t->dateTime('received_at_utc', 3);
            $t->string('status', 10);
            // No foreign key: the two tables point at each other, and SQLite cannot add one afterwards.
            $t->unsignedBigInteger('journal_entry_id')->nullable();
            $t->string('error', 500)->nullable();
            $t->string('actor', 100)->nullable();
            $t->unique(['company_id', 'idempotency_key']);
            $t->foreign('event_type_code')->references('code')->on('hisab_event_type');
        });
        $create('journal_entry', function (Blueprint $t) use ($company, $driver) {
            $t->id();
            $company($t);
            $t->foreignId('fiscal_period_id')->constrained('hisab_fiscal_period');
            $t->foreignId('voucher_type_id')->constrained('hisab_voucher_type');
            $t->string('voucher_no', 30)->nullable();
            $t->bigInteger('voucher_seq')->nullable();
            $t->date('voucher_date');
            $t->string('reference', 60)->nullable();
            // The PHP API accepts an empty text, and to Oracle that is NULL.
            $t->string('narration', 500)->nullable($driver === 'oracle');
            $t->string('currency_code', 3);
            $t->decimal('fx_rate', 19, 8)->default(1);
            $t->string('status', 10);
            $t->string('source_module', 20)->nullable();
            $t->string('source_doc_type', 30)->nullable();
            $t->string('source_doc_id', 60)->nullable();
            $t->foreignId('event_id')->nullable()->constrained('hisab_business_event');
            $t->foreignId('reversal_of_id')->nullable()->constrained('hisab_journal_entry');
            $t->foreignId('reversed_by_id')->nullable()->constrained('hisab_journal_entry');
            $t->date('auto_reverse_on')->nullable();
            $t->string('ic_link_id', 40)->nullable();
            $t->string('created_by', 100);
            $t->dateTime('created_at_utc', 3);
            $t->string('approved_by', 100)->nullable();
            $t->dateTime('approved_at_utc', 3)->nullable();
            $t->string('posted_by', 100)->nullable();
            $t->dateTime('posted_at_utc', 3)->nullable();
            $t->string('prev_hash', 64)->nullable();
            $t->string('row_hash', 64)->nullable();
            if (! in_array($driver, ['sqlsrv', 'oracle'], true)) {
                $t->unique(['company_id', 'voucher_type_id', 'voucher_no'], 'hisab_journal_entry_number');
            }
            $t->index(['company_id', 'voucher_date']);
            $t->index(['company_id', 'status']);
            $t->foreign('currency_code')->references('code')->on('hisab_currency');
        });
        $create('journal_line', function (Blueprint $t) {
            $t->id();
            $t->foreignId('entry_id')->constrained('hisab_journal_entry');
            $t->smallInteger('line_no');
            $t->foreignId('account_id')->constrained('hisab_account');
            $t->foreignId('party_id')->nullable()->constrained('hisab_party');
            $t->foreignId('cost_centre_id')->nullable()->constrained('hisab_cost_centre');
            $t->foreignId('fund_id')->nullable()->constrained('hisab_fund');
            $t->decimal('debit', 19, 4)->default(0);
            $t->decimal('credit', 19, 4)->default(0);
            $t->decimal('txn_debit', 19, 4)->nullable();
            $t->decimal('txn_credit', 19, 4)->nullable();
            $t->unsignedBigInteger('tax_code_id')->nullable();
            $t->decimal('tax_base', 19, 4)->nullable();
            $t->string('bill_ref', 40)->nullable();
            $t->date('due_date')->nullable();
            $t->string('instrument_type', 10)->nullable();
            $t->string('instrument_no', 30)->nullable();
            $t->date('instrument_date')->nullable();
            $t->string('line_narration', 300)->nullable();
            $t->unique(['entry_id', 'line_no']);
            $t->index(['account_id', 'entry_id']);
            $t->index('party_id');
            $t->index('fund_id');
        });
        $create('bill_allocation', function (Blueprint $t) use ($company) {
            $t->id();
            $company($t);
            $t->foreignId('line_id')->constrained('hisab_journal_line');
            $t->foreignId('against_line_id')->constrained('hisab_journal_line');
            $t->decimal('amount', 19, 4);
            $t->dateTime('allocated_at_utc', 3);
        });
        $create('audit_log', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->string('entity', 40);
            $t->string('entity_id', 60);
            $t->string('action', 20);
            $t->string('actor', 100);
            $t->dateTime('at_utc', 3);
            $t->longText('before_json')->nullable();
            $t->longText('after_json')->nullable();
            $t->string('prev_hash', 64)->nullable();
            $t->string('row_hash', 64);
            $t->index(['company_id', 'entity', 'entity_id']);
        });

        // Posting rules --------------------------------------------------------------------------------------------
        $create('posting_rule', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->nullable()->constrained('hisab_company');
            $t->string('event_type_code', 40);
            $t->string('voucher_type_code', 6);
            $t->string('voucher_type_cash', 6)->nullable();
            $t->string('voucher_type_bank', 6)->nullable();
            $t->integer('version');
            $t->date('effective_from');
            $t->date('effective_to')->nullable();
            $t->string('status', 10);
            $t->string('source', 80)->nullable();
            $t->unique(['company_id', 'event_type_code', 'version'], 'hisab_posting_rule_version');
            $t->foreign('event_type_code')->references('code')->on('hisab_event_type');
        });
        $create('posting_rule_line', function (Blueprint $t) {
            $t->id();
            $t->foreignId('rule_id')->constrained('hisab_posting_rule')->cascadeOnDelete();
            $t->smallInteger('seq');
            $t->string('side', 1);
            $t->string('account_ref', 60);
            $t->string('amount_expr', 100);
            $t->string('party_ref', 40)->nullable();
            $t->string('cost_centre_ref', 40)->nullable();
            $t->string('bill_ref', 40)->nullable();
            $t->string('condition_expr', 100)->nullable();
            $t->string('narration_tpl', 200)->nullable();
            $t->string('for_each', 40)->nullable();
            $t->string('fund_ref', 40)->nullable();
            $t->string('instrument_ref', 40)->nullable();
            $t->string('due_date_ref', 40)->nullable();
            $t->boolean('tax_tag')->default(false);
            $t->unique(['rule_id', 'seq']);
        });

        // What the schema builder cannot say. The core checks both rules itself; SQLite relies on that alone.
        $prefix = $db->getTablePrefix();
        if ($driver !== 'sqlite') {
            $db->statement("ALTER TABLE {$prefix}hisab_journal_line ADD CONSTRAINT {$prefix}hisab_line_one_side
                CHECK ((debit > 0 AND credit = 0) OR (credit > 0 AND debit = 0))");
        }
        if ($driver === 'sqlsrv') {
            // SQL Server counts two missing numbers as equal, so the index leaves drafts out.
            $db->statement("CREATE UNIQUE INDEX hisab_journal_entry_number ON {$prefix}hisab_journal_entry
                (company_id, voucher_type_id, voucher_no) WHERE voucher_no IS NOT NULL");
        }
        if ($driver === 'oracle') {
            // So does Oracle when another column of the index has a value. Rows with nothing but NULL are not in it.
            $db->statement("CREATE UNIQUE INDEX {$prefix}hisab_journal_entry_number ON {$prefix}hisab_journal_entry
                (CASE WHEN voucher_no IS NOT NULL THEN company_id END, CASE WHEN voucher_no IS NOT NULL THEN voucher_type_id END, voucher_no)");
        }
    }
};
