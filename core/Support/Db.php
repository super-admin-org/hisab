<?php

namespace OpenHisab\Support;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Expression;
use Illuminate\Database\Query\Grammars\Grammar;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;

/**
 * The database as the core sees it: one SQL dialect for every engine Laravel supports.
 *
 * The core and the report files name tables acc.<table>. PostgreSQL has them in schema acc, the other engines as
 * hisab_<table> after the connection's table prefix. In schema acc nothing gets a prefix: it is the books' own.
 * Oracle needs the package yajra/laravel-oci8. sql() also translates the few constructs that differ:
 *
 *   FOR UPDATE [OF alias]   at the end of a query; a table hint on SQL Server, nothing on SQLite (one writer anyway).
 *                           The table with the alias needs a column id
 *   LIMIT n                 at the end of a query that starts with SELECT; TOP on SQL Server, ROWNUM on Oracle
 *   TRUE, FALSE             1 and 0 on SQL Server and Oracle. Compare flags (x = TRUE), never use a flag as a condition
 *   x::text                 a cast
 */
final class Db
{
    private string $driver;

    /** @var array<string, string> */
    private array $translated = [];

    private ?Grammar $unprefixed = null;

    private function __construct(public Connection $connection)
    {
        $this->driver = $connection->getDriverName();
    }

    public static function on(ConnectionInterface|self $db): self
    {
        return $db instanceof self ? $db : new self($db);
    }

    public function isPostgres(): bool
    {
        return $this->driver === 'pgsql';
    }

    /** The name of a core table for the query builder: "account" or "account as a". */
    public function name(string $table): string
    {
        return ($this->isPostgres() ? 'acc.' : 'hisab_').$table;
    }

    public function table(string $table): Builder
    {
        if (! $this->isPostgres() || $this->connection->getTablePrefix() === '') {
            return $this->connection->table($this->name($table));
        }
        $this->unprefixed ??= $this->unprefixedGrammar();

        return (new Builder($this->connection, $this->unprefixed, $this->connection->getPostProcessor()))->from($this->name($table));
    }

    /** Make or drop tables in the callback. */
    public function schema(Closure $callback): void
    {
        if ($this->driver === 'oracle') {
            // Lengths count bytes by default, and a Bangla letter takes three.
            $semantics = $this->connection->selectOne("SELECT value FROM nls_session_parameters WHERE parameter = 'NLS_LENGTH_SEMANTICS'")->value;
            $this->connection->statement('ALTER SESSION SET NLS_LENGTH_SEMANTICS = CHAR');
            try {
                $callback();
            } finally {
                $this->connection->statement("ALTER SESSION SET NLS_LENGTH_SEMANTICS = {$semantics}");
            }

            return;
        }
        $prefix = $this->connection->getTablePrefix();
        if (! $this->isPostgres() || $prefix === '') {
            $callback();

            return;
        }
        // The schema grammar is made anew because before Laravel 12 it keeps a copy of the prefix.
        $this->connection->setTablePrefix('');
        $this->connection->useDefaultSchemaGrammar();
        try {
            $callback();
        } finally {
            $this->connection->setTablePrefix($prefix);
            $this->connection->useDefaultSchemaGrammar();
        }
    }

    /** Create a core table. Call it inside schema(). */
    public function create(string $table, Closure $columns): void
    {
        $this->connection->getSchemaBuilder()->create($this->name($table), function (Blueprint $t) use ($columns) {
            $columns($t);
            if ($this->driver === 'oracle') {
                // Its DATE has a time of day, which would come back with every value. As text a date sorts and compares the same.
                foreach ($t->getColumns() as $column) {
                    if ($column->type === 'date') {
                        $column->type = 'string';
                        $column->length = 10;
                    }
                    if ($column->useCurrent) {
                        // Early versions of the driver package leave this out.
                        $column->default = new Expression('CURRENT_TIMESTAMP');
                    }
                }
            }
        });
    }

    public function sql(string $sql): string
    {
        return $this->isPostgres() ? $sql : $this->translated[$sql] ??= $this->translate($sql);
    }

    /** @return list<object> */
    public function select(string $sql, array $bindings = []): array
    {
        // Never from a read replica: the core reads what it has just written, and what it is about to lock.
        return $this->connection->select($this->sql($sql), $bindings, false);
    }

    public function selectOne(string $sql, array $bindings = []): ?object
    {
        return $this->select($sql, $bindings)[0] ?? null;
    }

    public function insert(string $sql, array $bindings = []): void
    {
        $this->connection->insert($this->sql($sql), $bindings);
    }

    public function update(string $sql, array $bindings = []): int
    {
        return $this->connection->update($this->sql($sql), $bindings);
    }

    /** @param  array<string, mixed>  $values */
    public function insertGetId(string $table, array $values): int
    {
        return (int) $this->table($table)->insertGetId($values);
    }

    /**
     * Insert a row unless one with this key exists.
     *
     * @param  array<string, mixed>  $key
     * @param  array<string, mixed>  $values
     */
    public function insertMissing(string $table, array $key, array $values = []): void
    {
        if ($this->table($table)->where($key)->exists()) {
            return;
        }
        if ($this->driver === 'sqlsrv') {
            // It has no "insert or ignore". The update lock on the empty range makes a second inserter wait.
            if (! $this->table($table)->where($key)->lock('with(updlock, holdlock)')->exists()) {
                $this->table($table)->insert($key + $values);
            }

            return;
        }
        if ($this->driver === 'oracle') {
            // The second of two inserters waits for the first, then fails. Oracle undoes only that statement.
            try {
                $this->table($table)->insert($key + $values);
            } catch (QueryException $e) {
                if (! str_contains($e->getMessage(), 'ORA-00001')) {
                    throw $e;
                }
            }

            return;
        }
        $this->table($table)->insertOrIgnore($key + $values);
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function transaction(Closure $callback): mixed
    {
        // By default MySQL keeps reading the state from before it waited for a lock. The core checks periods and
        // duplicates after it has locked the company, so it must see what was committed meanwhile.
        if (in_array($this->driver, ['mysql', 'mariadb'], true) && $this->connection->transactionLevel() === 0) {
            $this->connection->statement('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        }
        // SQLite fails at once when a transaction that began with a read wants to write while another one writes.
        // One that begins with a write waits for its turn. (BEGIN IMMEDIATE is open to Laravel only from PHP 8.4.)
        if ($this->driver === 'sqlite' && $this->connection->transactionLevel() === 0) {
            return $this->connection->transaction(function () use ($callback) {
                $this->update('UPDATE acc.hash_chain_head SET company_id = company_id WHERE 1 = 0');

                return $callback();
            });
        }

        return $this->connection->transaction($callback);
    }

    /** Now in UTC, at whole seconds so that the value read back hashes the same. Only PostgreSQL stores an offset. */
    public function nowUtc(): string
    {
        return (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s').($this->isPostgres() ? '+00' : '');
    }

    /** The connection's grammar without the table prefix. Only the grammar: queries still run on the connection itself. */
    private function unprefixedGrammar(): Grammar
    {
        $grammar = clone $this->connection->getQueryGrammar();
        if (method_exists($grammar, 'setTablePrefix')) {
            $grammar->setTablePrefix('');

            return $grammar;
        }
        // From Laravel 12 on the grammar asks its connection for the prefix.
        $connection = clone $this->connection;
        $connection->setTablePrefix('');

        return new $grammar($connection);
    }

    private function translate(string $sql): string
    {
        $sql = rtrim($sql, "; \n\r\t");

        $lock = null;
        $sql = preg_replace_callback('/\s+FOR UPDATE(?: OF (\w+))?$/', function (array $m) use (&$lock) {
            $lock = $m[1] ?? '';

            return match ($this->driver) {
                'mysql', 'mariadb' => ' FOR UPDATE',
                'oracle' => ' FOR UPDATE'.($lock === '' ? '' : " OF {$lock}.id"),
                default => '',
            };
        }, $sql);

        if ($this->driver === 'sqlsrv') {
            if ($lock !== null) {
                $table = $lock === '' ? '/(\bFROM acc\.\w+)/' : '/(\bacc\.\w+ '.$lock.'\b)/';
                $sql = preg_replace($table, '$1 WITH (UPDLOCK, ROWLOCK)', $sql, 1);
            }
            if (preg_match('/\s+LIMIT (\d+)$/', $sql, $m)) {
                $sql = preg_replace('/^\s*SELECT\b/', "SELECT TOP ({$m[1]})", substr($sql, 0, -strlen($m[0])), 1);
            }
        }
        if ($this->driver === 'oracle' && preg_match('/\s+LIMIT (\d+)$/', $sql, $m)) {
            $sql = 'SELECT * FROM ('.substr($sql, 0, -strlen($m[0])).") WHERE ROWNUM <= {$m[1]}";
        }
        if (in_array($this->driver, ['sqlsrv', 'oracle'], true)) {
            $sql = preg_replace(['/\bTRUE\b/', '/\bFALSE\b/'], ['1', '0'], $sql);
        }

        $text = match ($this->driver) {
            'mysql', 'mariadb' => 'CHAR', 'sqlsrv' => 'VARCHAR(60)', 'oracle' => 'VARCHAR2(60)', default => 'TEXT',
        };
        $sql = preg_replace('/([\w.]+)::text\b/', "CAST(\$1 AS {$text})", $sql);

        return preg_replace('/\bacc\.(?=[a-z_]+\b)/', $this->connection->getTablePrefix().'hisab_', $sql);
    }
}
