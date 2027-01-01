<?php

namespace SuperAdmin\Admin\Hisab;

use Closure;
use OpenHisab\Support\Db;

/**
 * The company (set of books) that the request, job or command works in.
 *
 * Every query names it. PostgreSQL also reads it as the transaction-local setting app.company_id, which the row-level-security policies check.
 * It ends with the transaction, so it can never leak into another request on the same connection.
 */
final class CurrentCompany
{
    private static ?Closure $resolver = null;

    private ?int $id = null;

    public function __construct(private Db $db) {}

    /** Choose the company of each request, for example from the user or the session. Return its id, or null. */
    public static function resolveUsing(?Closure $resolver): void
    {
        self::$resolver = $resolver;
    }

    public function id(): ?int
    {
        if ($this->id !== null) {
            return $this->id;
        }
        // With a resolver its answer is final: falling back to another company could show the wrong books.
        $id = self::$resolver ? (self::$resolver)() : (config('hisab.company_id') ?: $this->only());

        return $id === null ? null : (int) $id;
    }

    /**
     * Run a callback in one transaction with this company's books open.
     *
     * @template T
     *
     * @param  Closure(int): T  $callback
     * @return T
     */
    public function run(int $companyId, Closure $callback): mixed
    {
        return $this->db->transaction(function () use ($companyId, $callback) {
            $previousId = $this->id;
            $previous = $this->db->isPostgres() ? $this->db->selectOne("SELECT current_setting('app.company_id', true) AS id")->id : null;
            $this->id = $companyId;
            $this->set((string) $companyId);
            try {
                $result = $callback($companyId);
            } finally {
                $this->id = $previousId;
            }
            // After an exception the rollback restores the setting by itself.
            $this->set((string) $previous);

            return $result;
        });
    }

    private function set(string $value): void
    {
        if ($this->db->isPostgres()) {
            $this->db->select("SELECT set_config('app.company_id', ?, true)", [$value]);
        }
    }

    /** The only company there is. Under row-level security none is visible, so such a host must name one. */
    private function only(): ?int
    {
        $rows = $this->db->select('SELECT id FROM acc.company LIMIT 2');

        return count($rows) === 1 ? (int) $rows[0]->id : null;
    }
}
