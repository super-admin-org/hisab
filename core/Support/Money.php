<?php

namespace OpenHisab\Support;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * Decimal money helpers. Amounts enter and leave as strings (spec §4 rule 13).
 */
final class Money
{
    public static function of(string|int|float|BigDecimal|null $value): BigDecimal
    {
        if ($value === null || $value === '') {
            return BigDecimal::zero();
        }

        if (is_float($value)) {
            // SQLite has no decimal type. 15 significant digits give back what was stored, without the binary noise.
            return BigDecimal::of(sprintf('%.15G', $value));
        }

        return BigDecimal::of($value instanceof BigDecimal ? $value : str_replace(',', '', (string) $value));
    }

    /** Half away from zero, as the spec requires (half up does exactly that in brick/math). */
    public static function round(BigDecimal $amount, int $minorUnits): BigDecimal
    {
        return $amount->toScale($minorUnits, self::halfUp());
    }

    /** To ten places, half up. */
    public static function divide(BigDecimal $amount, BigDecimal|int $by): BigDecimal
    {
        return $amount->dividedBy($by, 10, self::halfUp());
    }

    /** An integer or an enum case, named HalfUp instead of HALF_UP by later versions of brick/math. */
    private static function halfUp(): mixed
    {
        return constant(RoundingMode::class.(defined(RoundingMode::class.'::HalfUp') ? '::HalfUp' : '::HALF_UP'));
    }

    /** The form stored in NUMERIC(19,4) columns and hashed. */
    public static function db(BigDecimal $amount): string
    {
        return (string) $amount->toScale(4);
    }

    /** Report form: two decimal places, minus sign for negatives. */
    public static function out(string|int|float|BigDecimal|null $amount, int $scale = 2): string
    {
        return (string) self::of($amount)->toScale($scale, self::halfUp());
    }
}
