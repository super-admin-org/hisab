<?php

namespace SuperAdmin\Admin\Hisab;

use Brick\Math\BigDecimal;
use InvalidArgumentException;
use OpenHisab\Support\Money;

/**
 * The formula of a pay component, such as "BASIC * days_worked / days_in_month": numbers, names, + - * / and brackets.
 * Nothing is executed.
 */
final class Formula
{
    /** @var list<string> */
    private array $tokens;

    private int $at = 0;

    private function __construct(private string $text, private array $values) {}

    /** @param  array<string, string|int|BigDecimal>  $values */
    public static function evaluate(string $text, array $values): BigDecimal
    {
        $f = new self($text, $values);
        if (! preg_match_all('/\s*(\d+(?:\.\d+)?|[A-Za-z_]\w*|[-+*\/()])\s*/A', $text, $m) || implode('', $m[0]) !== $text) {
            throw $f->wrong();
        }
        $f->tokens = $m[1];
        $result = $f->sum();
        if ($f->at !== count($f->tokens)) {
            throw $f->wrong();
        }

        return $result;
    }

    private function sum(): BigDecimal
    {
        $value = $this->product();
        while (in_array($this->peek(), ['+', '-'], true)) {
            $value = $this->tokens[$this->at++] === '+' ? $value->plus($this->product()) : $value->minus($this->product());
        }

        return $value;
    }

    private function product(): BigDecimal
    {
        $value = $this->atom();
        while (in_array($this->peek(), ['*', '/'], true)) {
            $divide = $this->tokens[$this->at++] === '/';
            $right = $this->atom();
            if ($divide && $right->isZero()) {
                throw $this->wrong();
            }
            $value = $divide ? Money::divide($value, $right) : $value->multipliedBy($right);
        }

        return $value;
    }

    private function atom(): BigDecimal
    {
        $token = $this->tokens[$this->at++] ?? throw $this->wrong();
        if ($token === '-') {
            return $this->atom()->negated();
        }
        if ($token === '(') {
            $value = $this->sum();
            if (($this->tokens[$this->at++] ?? null) !== ')') {
                throw $this->wrong();
            }

            return $value;
        }
        if (is_numeric($token)) {
            return BigDecimal::of($token);
        }

        return Money::of($this->values[$token] ?? throw $this->wrong());
    }

    private function peek(): ?string
    {
        return $this->tokens[$this->at] ?? null;
    }

    private function wrong(): InvalidArgumentException
    {
        return new InvalidArgumentException(__('The formula ":formula" is not right.', ['formula' => $this->text]));
    }
}
