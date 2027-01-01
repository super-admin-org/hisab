<?php

namespace OpenHisab;

use OpenHisab\Support\Db;
use OpenHisab\Support\Sql;

/**
 * The audit and integrity checks of spec §10.12: every query in spec/reports/integrity, plus the recomputed
 * hash chains. A healthy company returns an empty list for every check.
 */
final class IntegrityChecker
{
    public function __construct(
        private Db $db,
        private Sql $sql,
        private HashChain $chain,
    ) {}

    /** @return array<string, list<array<string, mixed>>> */
    public function run(int $companyId, ?string $asOf = null): array
    {
        $asOf ??= $this->db->selectOne('SELECT MAX(end_date) AS d FROM acc.fiscal_year WHERE company_id = ?', [$companyId])?->d ?? date('Y-m-d');
        $params = ['company' => $companyId, 'to' => $asOf];

        $results = [];
        foreach (glob($this->sql->path('reports/integrity/*.sql')) as $file) {
            $name = basename($file, '.sql');
            [$query, $bindings] = Sql::bind($this->sql->report('integrity/'.$name), $params);
            $results[$name] = array_map(fn (object $r) => (array) $r, $this->db->select($query, $bindings));
        }
        $results['hash_chain'] = $this->chain->verify($companyId);

        return $results;
    }
}
