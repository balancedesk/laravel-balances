<?php

declare(strict_types=1);

namespace BalanceDesk\Balances\Support;

use BalanceDesk\Balances\Exceptions\InvalidAmount;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Brick\Math\RoundingMode;

/**
 * Decimal-string helpers. Amounts never pass through floats.
 *
 * "Human" amounts are what an admin types ("12.50"). bavix stores balances as
 * integers in minor units (1250 with decimal_places = 2).
 */
final class Amount
{
    /** Places the audit table keeps (decimal(38,8)). */
    public const MAX_DECIMAL_PLACES = 8;

    /** Far below what the audit table and bavix's integer columns hold, so sums fit too. */
    private const MAX_WHOLE_DIGITS = 20;

    /**
     * Validate and normalise a positive amount to exactly $decimalPlaces.
     *
     * Rejects zero, negatives, non-numeric input, and input with more precision
     * than the balance type allows (we refuse to silently round money).
     */
    public static function positive(string|int|float $amount, int $decimalPlaces): string
    {
        $value = self::parse($amount);

        if ($value->strippedOfTrailingZeros()->getScale() > $decimalPlaces) {
            throw new InvalidAmount("Use at most {$decimalPlaces} decimal places.");
        }

        if (! $value->isPositive()) {
            throw new InvalidAmount('The amount must be greater than zero.');
        }

        return (string) $value->toScale($decimalPlaces);
    }

    /** Validate a target balance for an adjustment; zero is allowed, negatives only if the caller allows them. */
    public static function target(string|int|float $amount, int $decimalPlaces, bool $allowNegative): string
    {
        $value = self::parse($amount);

        if ($value->strippedOfTrailingZeros()->getScale() > $decimalPlaces) {
            throw new InvalidAmount("Use at most {$decimalPlaces} decimal places.");
        }

        if ($value->isNegative() && ! $allowNegative) {
            throw new InvalidAmount('This balance type cannot go below zero.');
        }

        return (string) $value->toScale($decimalPlaces);
    }

    public static function fromMinor(string|int $minor, int $decimalPlaces): string
    {
        return (string) BigDecimal::ofUnscaledValue((string) $minor, $decimalPlaces);
    }

    public static function add(string $a, string $b, int $decimalPlaces): string
    {
        return (string) BigDecimal::of($a)->plus($b)->toScale($decimalPlaces, RoundingMode::Unnecessary);
    }

    public static function sub(string $a, string $b, int $decimalPlaces): string
    {
        return (string) BigDecimal::of($a)->minus($b)->toScale($decimalPlaces, RoundingMode::Unnecessary);
    }

    /** Rescale a stored amount (the audit table keeps 8 places) back to the wallet's precision. */
    public static function scale(string $a, int $decimalPlaces): string
    {
        return (string) BigDecimal::of($a)->toScale($decimalPlaces, RoundingMode::Unnecessary);
    }

    public static function negate(string $a): string
    {
        return (string) BigDecimal::of($a)->negated();
    }

    public static function compare(string $a, string $b): int
    {
        return BigDecimal::of($a)->compareTo($b);
    }

    public static function isZero(string $a): bool
    {
        return BigDecimal::of($a)->isZero();
    }

    public static function isNegative(string $a): bool
    {
        return BigDecimal::of($a)->isNegative();
    }

    public static function abs(string $a): string
    {
        return (string) BigDecimal::of($a)->abs();
    }

    private static function parse(string|int|float $amount): BigDecimal
    {
        // Without this PHP turns 12.5 into the integer 12 on its way through the facade.
        if (is_float($amount)) {
            if (floor($amount) !== $amount || abs($amount) >= 2 ** 53) {
                throw new InvalidAmount('Pass a decimal amount as a string, like "10.50", not as a float.');
            }

            $amount = (int) $amount;
        }

        $amount = is_string($amount) ? trim($amount) : $amount;

        if ($amount === '' || (is_string($amount) && ! preg_match('/^-?\d+(\.\d+)?$/', $amount))) {
            throw new InvalidAmount('Enter a plain number, like 10 or 10.50.');
        }

        try {
            $value = BigDecimal::of($amount);
        } catch (MathException) {
            throw new InvalidAmount('Enter a plain number, like 10 or 10.50.');
        }

        if ($value->abs()->isGreaterThanOrEqualTo('1'.str_repeat('0', self::MAX_WHOLE_DIGITS))) {
            throw new InvalidAmount('This amount is too large.');
        }

        return $value;
    }
}
