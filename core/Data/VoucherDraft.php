<?php

namespace OpenHisab\Data;

/**
 * A voucher before posting. sourceModule 'GL' marks a manual voucher, which may not touch ledgers with
 * allow_manual = false (control and tax accounts, spec §7.2).
 */
final class VoucherDraft
{
    /**
     * @param  list<VoucherLine>  $lines
     */
    public function __construct(
        public int $companyId,
        public string $voucherType,
        public string $date,
        public string $narration,
        public array $lines,
        public ?string $reference = null,
        public string $sourceModule = 'GL',
        public ?string $sourceDocType = null,
        public ?string $sourceDocId = null,
        public ?string $autoReverseOn = null,
        public bool $yearEndAdjustment = false,
    ) {}
}
