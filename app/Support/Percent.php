<?php

namespace App\Support;

use InvalidArgumentException;

/**
 * Integer percentages on integer cents. No floats touch a price.
 */
final class Percent
{
    /**
     * $percent of $cents, rounded half up to the nearest cent.
     */
    public static function of(int $cents, int $percent): int
    {
        if ($cents < 0 || $percent < 0) {
            throw new InvalidArgumentException('Percent::of expects non-negative cents and percent.');
        }

        return intdiv($cents * $percent + 50, 100);
    }

    /**
     * Change from $before to $after in basis points (-4000 means -40.00 %).
     */
    public static function changeInBasisPoints(int $before, int $after): int
    {
        if ($before === 0) {
            return 0;
        }

        $delta = ($after - $before) * 10000;

        return $delta >= 0
            ? intdiv($delta + intdiv($before, 2), $before)
            : -intdiv(-$delta + intdiv($before, 2), $before);
    }
}
