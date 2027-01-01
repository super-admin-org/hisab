<?php

namespace OpenHisab\Support;

use DateTimeImmutable;
use DateTimeZone;

/**
 * UTC timestamps as the core hashes them.
 */
final class Clock
{
    /** ISO-8601 UTC form used in hashes, from a timestamp string of any database. Without an offset it is UTC. */
    public static function iso(?string $timestamp): ?string
    {
        if ($timestamp === null) {
            return null;
        }

        return (new DateTimeImmutable($timestamp, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }
}
