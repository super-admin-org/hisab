<?php

namespace OpenHisab;

use RuntimeException;

/**
 * A rule of the core was broken. The code is one of the spec's typed errors (spec §12) or a code
 * this port adds; the operation that threw changed nothing.
 */
final class LedgerException extends RuntimeException
{
    // spec §12
    public const UNBALANCED = 'UNBALANCED';
    public const PERIOD_LOCKED = 'PERIOD_LOCKED';
    public const BANK_LOCKED = 'BANK_LOCKED';
    public const GROUP_ACCOUNT = 'GROUP_ACCOUNT';
    public const PARTY_REQUIRED = 'PARTY_REQUIRED';
    public const COST_CENTRE_REQUIRED = 'COST_CENTRE_REQUIRED';
    public const NO_POSTING_RULE = 'NO_POSTING_RULE';
    public const DUPLICATE_EVENT = 'DUPLICATE_EVENT';
    public const SELF_APPROVAL = 'SELF_APPROVAL';
    public const ALREADY_POSTED = 'ALREADY_POSTED';
    public const ROUNDING_OVER_TOLERANCE = 'ROUNDING_OVER_TOLERANCE';

    // added by this port
    public const INVALID_LINE = 'INVALID_LINE';
    public const NO_LINES = 'NO_LINES';                       // docs/01 M5
    public const UNKNOWN_REFERENCE = 'UNKNOWN_REFERENCE';     // account, party, cost centre, fund or type
    public const INACTIVE_ACCOUNT = 'INACTIVE_ACCOUNT';
    public const MANUAL_NOT_ALLOWED = 'MANUAL_NOT_ALLOWED';   // allow_manual = false and source GL
    public const NO_PERIOD = 'NO_PERIOD';
    public const OPENING_RULE = 'OPENING_RULE';               // spec §4 rule 10
    public const NOT_APPROVED = 'NOT_APPROVED';
    public const INVALID_STATE = 'INVALID_STATE';
    public const ALREADY_REVERSED = 'ALREADY_REVERSED';
    public const NOT_FOUND = 'NOT_FOUND';

    // phase 2: events, rules and funds (docs/04 P2, docs/05 §10)
    public const INVALID_EVENT = 'INVALID_EVENT';
    public const RULE_INVALID = 'RULE_INVALID';             // a rule line cannot be evaluated for this event
    public const FUND_REQUIRED = 'FUND_REQUIRED';
    public const FUND_RESTRICTED = 'FUND_RESTRICTED';
    public const FUND_INACTIVE = 'FUND_INACTIVE';

    /**
     * @param  array<string, mixed>  $context
     */
    public function __construct(public string $errorCode, string $message = '', public array $context = [])
    {
        parent::__construct($message === '' ? $errorCode : $errorCode.': '.$message);
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public static function because(string $code, string $message = '', array $context = []): self
    {
        return new self($code, $message, $context);
    }
}
