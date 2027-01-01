<?php

namespace SuperAdmin\Admin\Hisab;

use RuntimeException;

/** An entry that is allowed but looks wrong. The user must say that it is right. */
final class NeedsConfirmation extends RuntimeException
{
    /** @param  array<string, string>  $warnings  code => text */
    public function __construct(public array $warnings)
    {
        parent::__construct(implode(' ', $warnings));
    }
}
