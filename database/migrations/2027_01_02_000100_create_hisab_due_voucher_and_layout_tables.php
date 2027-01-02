<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use OpenHisab\Support\Db as Books;

/** The vouchers of dues that count in their own month, and the reports a company designs itself. */
return new class extends Migration
{
    private const MARK = 'super-admin-org/hisab';

    /** In the order they are made. */
    private const TABLES = ['demand_voucher', 'entry_receivable', 'report_layout'];

    public function getConnection()
    {
        return config('hisab.connection');
    }

    public function up(): void
    {
        $books = Books::on(DB::connection($this->getConnection()));
        // Like the tables they refer to, these outlive migrate:fresh, which empties only the search path.
        if ($books->isPostgres() && $books->connection->selectOne("SELECT to_regclass('acc.report_layout') AS found")->found !== null) {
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
            $books->connection->unprepared("COMMENT ON TABLE acc.report_layout IS '".self::MARK."'");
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

        // A demand with a DEMAND row here is in the books. WAIVE and CANCEL rows take it out again, in part or whole.
        $create('demand_voucher', function (Blueprint $t) use ($ref, $books) {
            $t->id();
            $ref($t, 'demand_id', 'charge_demand');
            $t->string('kind', 7);
            $ref($t, 'journal_entry_id', 'journal_entry');
            $t->string('voucher_no', 30);
            $ref($t, 'receivable_id', 'account');
            $ref($t, 'income_id', 'account');
            $t->foreignId('fund_id')->nullable()->constrained($books->name('fund'));
        });
        // What an entry took off a party's debt: for dues in the books, and in advance for dues still to come.
        $create('entry_receivable', function (Blueprint $t) use ($ref) {
            $ref($t, 'entry_id', 'entry');
            $t->decimal('amount', 19, 4);
            $t->primary('entry_id');
        });
        $create('report_layout', function (Blueprint $t) {
            $t->id();
            $t->string('name', 150);
            $t->boolean('landscape')->default(false);
            $t->boolean('letterhead')->default(true);
            $t->boolean('heading')->default(true);
            $t->longText('blocks');
            $t->integer('sort')->default(100);
        });
    }

    public function down(): void
    {
        $books = Books::on(DB::connection($this->getConnection()));
        // Only what this migration made.
        if ($books->isPostgres() && $books->connection->selectOne("SELECT obj_description(to_regclass('acc.report_layout'), 'pg_class') AS mark")->mark !== self::MARK) {
            return;
        }
        $books->schema(function () use ($books) {
            foreach (array_reverse(self::TABLES) as $table) {
                $books->connection->getSchemaBuilder()->dropIfExists($books->name($table));
            }
        });
    }
};
