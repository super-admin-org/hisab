<?php

namespace SuperAdmin\Admin\Hisab;

use Brick\Math\BigDecimal;
use OpenHisab\Support\Money;

/** How the screens and prints show amounts. */
final class Format
{
    private const BANGLA = ['০', '১', '২', '৩', '৪', '৫', '৬', '৭', '৮', '৯'];

    /** @var array<string, array<string, string>> */
    private static array $words = [];

    public static function money($amount): string
    {
        $books = app(Books::class);
        $text = Money::out($amount);
        $sign = str_starts_with($text, '-') ? '-' : '';
        [$whole, $part] = explode('.', ltrim($text, '-'));
        $whole = $books->setting('grouping') === 'SOUTH_ASIAN'
            ? preg_replace('/\B(?=(\d{2})+(?!\d))/', ',', substr($whole, 0, -3)).(strlen($whole) > 3 ? ',' : '').substr($whole, -3)
            : preg_replace('/\B(?=(\d{3})+(?!\d))/', ',', $whole);

        return self::digits($sign.$whole.'.'.$part);
    }

    /** The digits the company chose. */
    public static function digits(string $text): string
    {
        return app(Books::class)->setting('digits') === 'BENG' ? strtr($text, array_combine(range(0, 9), self::BANGLA)) : $text;
    }

    public static function latin(string $text): string
    {
        return strtr($text, array_combine(self::BANGLA, range(0, 9)));
    }

    public static function words($amount): string
    {
        $books = app(Books::class);
        $locale = str_starts_with(app()->getLocale(), 'bn') ? 'bn' : 'en';
        $w = self::table($locale);
        [$whole, $part] = explode('.', Money::out(Money::of($amount)->abs()));
        $international = $locale === 'en' && $books->setting('grouping') === 'INTL';
        $text = $international ? self::international($whole, $w) : self::southAsian($whole, $w);

        $currency = $books->company()->base_currency;
        if ($currency === 'BDT') {
            $parts = [$w['prefix'], $text, $w['currency'], (int) $part > 0 ? $w[(string) (int) $part].' '.$w['minor_unit'] : '', $w['suffix']];
        } else {
            $parts = [$currency, $text, (int) $part > 0 ? self::digits($part.'/100') : '', $w['suffix']];
        }

        return implode(' ', array_filter(array_map('trim', $parts), fn ($p) => $p !== ''));
    }

    private static function southAsian(string $number, array $w): string
    {
        $n = BigDecimal::of($number);
        if ($n->isZero()) {
            return $w['0'];
        }
        $number = (string) $n;
        $parts = [];
        if (strlen($number) > 7) {
            $parts[] = self::southAsian(substr($number, 0, -7), $w).' '.$w['crore'];
        }
        $n = (int) substr($number, -7);
        foreach ([100000 => 'lakh', 1000 => 'thousand'] as $unit => $name) {
            if ($n >= $unit) {
                $parts[] = $w[(string) intdiv($n, $unit)].' '.$w[$name];
                $n %= $unit;
            }
        }
        $parts[] = self::hundreds($n, $w);

        return implode(' ', array_filter($parts));
    }

    private static function international(string $number, array $w): string
    {
        $groups = array_reverse(array_map('strrev', str_split(strrev($number), 3)));
        $names = ['', $w['thousand'], 'Million', 'Billion', 'Trillion', 'Quadrillion'];
        $parts = [];
        foreach ($groups as $i => $group) {
            if ((int) $group > 0) {
                $parts[] = trim(self::hundreds((int) $group, $w).' '.$names[count($groups) - 1 - $i]);
            }
        }

        return $parts === [] ? $w['0'] : implode(' ', $parts);
    }

    private static function hundreds(int $n, array $w): string
    {
        $text = $n >= 100 ? $w[(string) intdiv($n, 100)].$w['hundred_joiner'].$w['hundred'] : '';

        return trim($text.($n % 100 > 0 ? ' '.$w[(string) ($n % 100)] : ''));
    }

    private static function table(string $locale): array
    {
        if (! isset(self::$words[$locale])) {
            $rows = array_map(fn ($line) => str_getcsv($line, ',', '"', ''), file(HisabServiceProvider::SPEC."/packs/country-bd/number_words_{$locale}.csv", FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES));
            self::$words[$locale] = array_column(array_slice($rows, 1), 1, 0);
        }

        return self::$words[$locale];
    }
}
