<?php

defined( 'ABSPATH' ) || exit;

/**
 * How many decimals each currency has, its ISO 4217 minor unit (JPY none, USD two,
 * KWD three), and an amount read into and written from its minor units: PaymentHood's
 * merchant API v2 takes and writes money as a decimal string of exactly its currency's
 * decimals ("1234" JPY, "25.50" USD) and refuses one of more.
 *
 * The table mirrors PaymentHood's own (CurrencyMinorUnits): a change there is made here
 * too.
 *
 * Pure: it reads no setting, so the checks in tests/ run it without WordPress.
 */
final class PaymentHood_Currency_Decimals
{
    /**
     * ISO 4217's currencies whose minor unit is not two decimals; every other has two.
     */
    private const NOT_TWO = array(
        'BIF' => 0, 'CLP' => 0, 'DJF' => 0, 'GNF' => 0, 'ISK' => 0, 'JPY' => 0, 'KMF' => 0, 'KRW' => 0, 'PYG' => 0,
        'RWF' => 0, 'UGX' => 0, 'UYI' => 0, 'VND' => 0, 'VUV' => 0, 'XAF' => 0, 'XOF' => 0, 'XPF' => 0,
        'BHD' => 3, 'IQD' => 3, 'JOD' => 3, 'KWD' => 3, 'LYD' => 3, 'OMR' => 3, 'TND' => 3,
        'CLF' => 4, 'UYW' => 4,
    );

    /**
     * The decimals of a currency's ISO 4217 code, in any case ("jpy").
     */
    public static function of(string $currency): int
    {
        return self::NOT_TWO[strtoupper(trim($currency))] ?? 2;
    }

    /**
     * An amount in its currency's minor units (¥1234 is 1234, $25.50 is 2550), its
     * decimal string read as it was given, never rounded first: "1234.00" of JPY is
     * 1234, as its decimals are zeros, and "1234.5" is no amount, never 1235. Null for
     * anything else: a fraction the currency does not have, a sign, an exponent, a space,
     * no number, or more minor units than $max (an int of 32-bit PHP).
     *
     * @param mixed $amount A decimal string, as WooCommerce keeps amounts, or a number.
     */
    public static function to_minor_units($amount, string $currency, int $max = PHP_INT_MAX): ?int
    {
        $decimals = self::of($currency);

        if (is_int($amount)) {
            $amount = (string) $amount;
        } elseif (is_float($amount)) {
            $amount = self::get_float_text($amount, $decimals);
        }

        if (!is_string($amount) || preg_match('/^([0-9]{1,13})(?:\.([0-9]+))?$/D', $amount, $parts) !== 1) {
            return null;
        }

        // Its zeros past the currency's decimals are no fraction
        $fraction = rtrim($parts[2] ?? '', '0');

        if (strlen($fraction) > $decimals) {
            return null;
        }

        // The minor units as digits, compared with the largest int before they are one
        $units = ltrim($parts[1] . str_pad($fraction, $decimals, '0'), '0');
        $units = $units === '' ? '0' : $units;
        $most = (string) $max;

        if (strlen($units) > strlen($most) || (strlen($units) === strlen($most) && strcmp($units, $most) > 0)) {
            return null;
        }

        return (int) $units;
    }

    /**
     * Minor units as the merchant API v2 writes money: a decimal string of exactly the
     * currency's decimals ("1234" of JPY, "25.50" of USD, "1.500" of KWD).
     */
    public static function format(int $units, string $currency): string
    {
        $decimals = self::of($currency);
        $digits = (string) $units;

        if ($decimals === 0) {
            return $digits;
        }

        $digits = str_pad($digits, $decimals + 1, '0', STR_PAD_LEFT);

        return substr($digits, 0, -$decimals) . '.' . substr($digits, -$decimals);
    }

    /**
     * A float's text where it is exactly an amount of the currency's decimals at most
     * (25.5 is "25.5", 1234.0 is "1234"); null where it is not (0.1 + 0.2, or 9.999 of
     * USD), as rounding it would make it another amount.
     */
    private static function get_float_text(float $amount, int $decimals): ?string
    {
        for ($places = 0; $places <= $decimals; $places++) {
            $text = number_format($amount, $places, '.', '');

            if ((float) $text === $amount) {
                return $text;
            }
        }

        return null;
    }
}
