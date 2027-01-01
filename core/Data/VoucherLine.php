<?php

namespace OpenHisab\Data;

/**
 * One line of a voucher as the host sends it. Accounts, parties, cost centres and funds are given by code.
 * Exactly one of debit or credit is set; amounts are decimal strings.
 */
final class VoucherLine
{
    public function __construct(
        public string $account,
        public ?string $debit = null,
        public ?string $credit = null,
        public ?string $party = null,
        public ?string $costCentre = null,
        public ?string $fund = null,
        public ?string $billRef = null,
        public ?string $dueDate = null,
        public ?string $instrumentType = null,
        public ?string $instrumentNo = null,
        public ?string $instrumentDate = null,
        public ?string $narration = null,
        public ?string $taxBase = null,
    ) {}

    public static function debit(string $account, string $amount, mixed ...$more): self
    {
        return new self($account, $amount, null, ...$more);
    }

    public static function credit(string $account, string $amount, mixed ...$more): self
    {
        return new self($account, null, $amount, ...$more);
    }
}
