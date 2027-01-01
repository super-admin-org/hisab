<?php

namespace OpenHisab;

use OpenHisab\Support\Canonical;
use OpenHisab\Support\Clock;
use OpenHisab\Support\Db;

/**
 * Append-only audit log with its own hash chain (docs/01 H3). The application role cannot update or delete rows.
 * Callers must hold the company's chain head lock (HashChain::lockHead) so the chain stays linear.
 */
final class AuditLog
{
    public function __construct(private Db $db) {}

    /**
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     */
    public function record(int $companyId, string $entity, string|int $entityId, string $action, string $actor, ?array $before = null, ?array $after = null): void
    {
        $head = $this->db->selectOne('SELECT last_audit_hash FROM acc.hash_chain_head WHERE company_id = ? FOR UPDATE', [$companyId]);
        $row = (object) [
            'company_id' => $companyId,
            'entity' => $entity,
            'entity_id' => (string) $entityId,
            'action' => $action,
            'actor' => $actor,
            'at_utc' => $this->db->nowUtc(),
            'before_json' => $before === null ? null : Canonical::json($before),
            'after_json' => $after === null ? null : Canonical::json($after),
        ];
        $prev = $head?->last_audit_hash;
        $hash = Canonical::hash($prev, self::payload($row));

        $id = $this->db->insertGetId('audit_log', (array) $row + ['prev_hash' => $prev, 'row_hash' => $hash]);

        $this->db->update('UPDATE acc.hash_chain_head SET last_audit_id = ?, last_audit_hash = ? WHERE company_id = ?', [$id, $hash, $companyId]);
    }

    /** The hashed form of an audit row, the same whether built before insert or read back. */
    public static function payload(object $row): array
    {
        $decode = fn (?string $json) => $json === null ? null : json_decode($json, true, 512, JSON_THROW_ON_ERROR);

        return [
            'company_id' => (int) $row->company_id,
            'entity' => $row->entity,
            'entity_id' => (string) $row->entity_id,
            'action' => $row->action,
            'actor' => $row->actor,
            'at_utc' => Clock::iso($row->at_utc),
            'before' => $decode($row->before_json),
            'after' => $decode($row->after_json),
        ];
    }
}
