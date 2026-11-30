<?php

/**
 * Arbitrary precision integer arithmetic on decimal limbs.
 *
 * PHP version 8.1+
 *
 * @license   http://www.opensource.org/licenses/mit-license.html  MIT License
 */

namespace bcmath_compat;

/**
 * Multiplication, division, square roots and powers of non-negative integers, computed
 * on arrays of decimal limbs (#127).
 *
 * BCMath uses this class when GMP is not available. phpseclib's pure PHP engines, which
 * computed these before 2.0, keep numbers in binary limbs, and converting a decimal
 * string to them and back costs more than the arithmetic itself. A limb here holds DIGITS decimal digits, so the conversion
 * is only a split and a join of the digit string.
 *
 * Limb arrays are lists of ints in 0..BASE - 1, least significant first, and have no
 * zero limbs at the top except for the zero [0]. The digit strings taken and returned
 * are [0-9]+; the ones taken may have leading zeros.
 *
 * @internal
 */
final class DecimalLimbs
{
    /** Decimal digits per limb: a product of two limbs, BASE^2, fits in an int. */
    private const DIGITS = \PHP_INT_SIZE >= 8 ? 9 : 4;

    /** 10^DIGITS */
    private const BASE = \PHP_INT_SIZE >= 8 ? 1000000000 : 10000;

    /**
     * Rows of a schoolbook product added to a cell between two carry passes.
     *
     * A cell holds less than BASE after a carry pass and then gets at most one
     * product of two limbs, below BASE^2, per row. BASE + MUL_ROWS * BASE^2 plus the
     * carry from the cell below must stay below PHP_INT_MAX: about 9.0 * 10^18 with
     * 9 rows on 64-bit PHP, and about 2.1 * 10^9 with 21 rows on 32-bit PHP.
     */
    private const MUL_ROWS = \PHP_INT_SIZE >= 8 ? 9 : 21;

    /** Like MUL_ROWS for a square, whose rows add twice the product of two limbs. */
    private const SQUARE_ROWS = \PHP_INT_SIZE >= 8 ? 4 : 10;

    /**
     * Operands of at least this many limbs are multiplied with Karatsuba's method.
     *
     * Measured with PHP 8.5 on 64-bit PHP: the schoolbook method is faster below
     * about 40 limbs and Karatsuba's method above about 60 (#127).
     */
    private const KARATSUBA_LIMBS = 48;

    /**
     * A modulus of at most this value is computed with PHP integers in self::powmod(),
     * since the product of two remainders, (MODULUS_MAX - 1)^2, fits in an int.
     */
    private const INT_MODULUS_MAX = \PHP_INT_SIZE >= 8 ? 3037000499 : 46340;

    /** Bytes converted to or from limbs at a time: 256^BYTES * BASE fits in an int. */
    private const BYTES = \PHP_INT_SIZE >= 8 ? 3 : 1;

    /**
     * self::powmod() widens its window by one bit for each of these lengths of the
     * exponent in bits that is exceeded (the thresholds of phpseclib's slidingWindow()).
     */
    private const WINDOW_THRESHOLDS = [7, 25, 81, 241, 673, 1793];

    /**
     * $a * $b.
     *
     * @param string $a [0-9]+
     * @param string $b [0-9]+
     *
     * @return string (0|[1-9][0-9]*)
     */
    public static function multiply(string $a, string $b): string
    {
        $x = self::fromDigits($a);
        if ($a === $b) {
            return self::toDigits(self::square($x));
        }

        return self::toDigits(self::mul($x, self::fromDigits($b)));
    }

    /**
     * The quotient and remainder of $a / $b, which must not be zero.
     *
     * @param string $a [0-9]+
     * @param string $b [0-9]+
     *
     * @return array{0: string, 1: string} (0|[1-9][0-9]*) each
     */
    public static function divide(string $a, string $b): array
    {
        [$quotient, $remainder] = self::divmod(self::fromDigits($a), self::fromDigits($b));

        return [self::toDigits($quotient), self::toDigits($remainder)];
    }

    /**
     * floor(sqrt($a)).
     *
     * @param string $a [0-9]+
     *
     * @return string (0|[1-9][0-9]*)
     */
    public static function sqrt(string $a): string
    {
        return self::toDigits(self::isqrt(self::fromDigits($a)));
    }

    /**
     * $base ** $exponent for $exponent > 0.
     *
     * @param string $base [0-9]+
     *
     * @return string (0|[1-9][0-9]*)
     */
    public static function pow(string $base, int $exponent): string
    {
        // Square-and-multiply: about 2 * log2(exponent) multiplications instead of one
        // per unit of the exponent.
        $result = [1];
        $square = self::fromDigits($base);
        for ($n = $exponent; $n > 0; $n >>= 1) {
            if (($n & 1) === 1) {
                $result = self::mul($result, $square);
            }
            if ($n > 1) {
                $square = self::square($square);
            }
        }

        return self::toDigits($result);
    }

    /**
     * $base ** $exponent mod $modulus for $modulus > 1.
     *
     * A modulus that fits in an int is computed with ints, consuming the exponent one
     * decimal digit at a time. A larger one is computed by the sliding window method on
     * the bits of the exponent (HAC 14.85), with Barrett's reduction.
     *
     * @param string $base [0-9]+
     * @param string $exponent [0-9]+
     * @param string $modulus [0-9]+, greater than 1
     *
     * @return string (0|[1-9][0-9]*)
     */
    public static function powmod(string $base, string $exponent, string $modulus): string
    {
        $exponent = ltrim($exponent, '0');
        if ($exponent === '') {
            // x^0 mod n = 1 for n > 1
            return '1';
        }
        $n = self::fromDigits($modulus);
        if (count($n) <= 2 && self::limbsValue($n) <= self::INT_MODULUS_MAX) {
            return (string) self::powmodInt(self::fromDigits($base), $exponent, self::limbsValue($n));
        }

        $bits = self::toBits($exponent);
        $length = strlen($bits);
        $window = 1;
        foreach (self::WINDOW_THRESHOLDS as $threshold) {
            if ($length > $threshold) {
                ++$window;
            }
        }

        $mu = self::barrettFactor($n);
        $x = self::divmod(self::fromDigits($base), $n)[1];
        // $odd[$i] = $x^$i mod $n for the odd $i below 2^$window
        $odd = [1 => $x];
        if ($window > 1) {
            $square = self::reduce(self::square($x), $n, $mu);
            for ($i = 3; $i < 1 << $window; $i += 2) {
                $odd[$i] = self::reduce(self::mul($odd[$i - 2], $square), $n, $mu);
            }
        }

        // The bits start with a 1, so the first window sets $result
        $result = [1];
        $first = true;
        for ($i = 0; $i < $length;) {
            if ($bits[$i] === '0') {
                $result = self::reduce(self::square($result), $n, $mu);
                ++$i;

                continue;
            }
            // The longest run of at most $window bits from $i that ends with a 1
            $end = min($i + $window, $length) - 1;
            while ($bits[$end] === '0') {
                --$end;
            }
            $value = (int) bindec(substr($bits, $i, $end - $i + 1));
            if ($first) {
                $result = $odd[$value];
                $first = false;
            } else {
                for ($j = $i; $j <= $end; ++$j) {
                    $result = self::reduce(self::square($result), $n, $mu);
                }
                $result = self::reduce(self::mul($result, $odd[$value]), $n, $mu);
            }
            $i = $end + 1;
        }

        return self::toDigits($result);
    }

    /**
     * The bytes of the binary representation of an integer, most significant first and
     * without leading zero bytes ('' for zero).
     *
     * @param string $digits [0-9]+
     */
    public static function toBytes(string $digits): string
    {
        $a = self::fromDigits($digits);
        $chunks = [];
        while (count($a) > 1 || $a[0] !== 0) {
            [$a, $chunks[]] = self::divSmall($a, 1 << 8 * self::BYTES);
        }
        $bytes = '';
        for ($i = count($chunks) - 1; $i >= 0; --$i) {
            $bytes .= substr(pack('N', $chunks[$i]), 4 - self::BYTES);
        }

        return ltrim($bytes, "\0");
    }

    /**
     * The integer of the binary representation $bytes, most significant first.
     *
     * @return string (0|[1-9][0-9]*)
     */
    public static function fromBytes(string $bytes): string
    {
        $base = self::BASE;
        $multiplier = 1 << 8 * self::BYTES;
        $length = strlen($bytes);
        $pad = (self::BYTES - $length % self::BYTES) % self::BYTES;
        $bytes = str_repeat("\0", $pad).$bytes;
        $length += $pad;
        $a = [0];
        for ($i = 0; $i < $length; $i += self::BYTES) {
            // $a = $a * 256^BYTES + the next BYTES bytes
            $carry = (int) hexdec(bin2hex(substr($bytes, $i, self::BYTES)));
            foreach ($a as $j => $aj) {
                $t = $aj * $multiplier + $carry;
                $carry = intdiv($t, $base);
                $a[$j] = $t - $carry * $base;
            }
            while ($carry > 0) {
                $next = intdiv($carry, $base);
                $a[] = $carry - $next * $base;
                $carry = $next;
            }
        }

        return self::toDigits(self::trim($a));
    }

    /**
     * The bits of an integer above zero, most significant first: [1][01]*.
     *
     * @param string $digits [0-9]+
     */
    public static function toBits(string $digits): string
    {
        $bits = '';
        foreach (str_split(self::toBytes($digits)) as $byte) {
            $bits .= sprintf('%08b', ord($byte));
        }

        return ltrim($bits, '0');
    }

    /**
     * floor(BASE^(2k) / $n) for a $n of k limbs, the factor of Barrett's reduction.
     *
     * @param array<int, int> $n
     *
     * @return array<int, int>
     */
    private static function barrettFactor(array $n): array
    {
        $power = array_fill(0, 2 * count($n), 0);
        $power[] = 1;

        return self::divmod($power, $n)[0];
    }

    /**
     * $x mod $n for $x below BASE^(2k), where $n has k limbs, by Barrett's reduction
     * (HAC 14.42).
     *
     * The quotient is estimated from the top limbs of $x and $mu, and is at most 2 below
     * the true one, so that a product and a subtraction replace a long division.
     *
     * @param array<int, int> $x
     * @param array<int, int> $n
     * @param array<int, int> $mu self::barrettFactor($n)
     *
     * @return array<int, int>
     */
    private static function reduce(array $x, array $n, array $mu): array
    {
        $k = count($n);
        if (count($x) < $k) {
            return $x;
        }

        // q = floor(floor($x / BASE^(k-1)) * $mu / BASE^(k+1)), without the products
        // below BASE^(k-1): they add up to less than (k + 1) * BASE^k, which makes q at
        // most one smaller
        $q = array_slice(self::mulHigh(array_slice($x, $k - 1), $mu, $k - 1), $k + 1);
        if ($q === []) {
            $r = $x;
        } else {
            // $x - $q * $n, which is below 3 * $n, from the bottom k + 1 limbs of both
            $r = self::subtractLow(array_slice($x, 0, $k + 1), self::mulLow($q, $n, $k + 1));
        }
        while (self::compare($r, $n) >= 0) {
            $r = self::subtract($r, $n);
        }

        return $r;
    }

    /**
     * $a * $b without the products of two limbs below BASE^$from, with the carries of
     * MUL_ROWS rows done in one pass. The products left out add up to less than
     * min(count($a), count($b)) * BASE^($from + 1), and the result may have zero limbs
     * at the top.
     *
     * @param array<int, int> $a
     * @param array<int, int> $b
     *
     * @return array<int, int>
     */
    private static function mulHigh(array $a, array $b, int $from): array
    {
        $countA = count($a);
        $countB = count($b);
        $result = array_fill(0, $countA + $countB, 0);
        $rows = 0;
        for ($i = 0; $i < $countB; ++$i) {
            $bi = $b[$i];
            if ($bi !== 0) {
                for ($j = max(0, $from - $i), $k = $i + $j; $j < $countA; ++$j) {
                    $result[$k++] += $a[$j] * $bi;
                }
            }
            if (++$rows === self::MUL_ROWS || $i === $countB - 1) {
                self::carry($result, $i - $rows + 1, $i + $countA);
                $rows = 0;
            }
        }

        return $result;
    }

    /**
     * The bottom $limit limbs of $a * $b, with the carries of MUL_ROWS rows done in one pass.
     *
     * @param array<int, int> $a
     * @param array<int, int> $b
     *
     * @return array<int, int>
     */
    private static function mulLow(array $a, array $b, int $limit): array
    {
        $countA = count($a);
        $countB = min(count($b), $limit);
        $result = array_fill(0, $limit, 0);
        $rows = 0;
        for ($i = 0; $i < $countB; ++$i) {
            $bi = $b[$i];
            if ($bi !== 0) {
                $end = min($countA, $limit - $i);
                for ($j = 0, $k = $i; $j < $end; ++$j) {
                    $result[$k++] += $a[$j] * $bi;
                }
            }
            if (++$rows === self::MUL_ROWS || $i === $countB - 1) {
                // The carry out of the top cell is dropped: the result is modulo BASE^$limit
                self::carry($result, $i - $rows + 1, $limit);
                $rows = 0;
            }
        }

        return $result;
    }

    /**
     * ($a - $b) mod BASE^count($b), for count($a) <= count($b).
     *
     * @param array<int, int> $a
     * @param array<int, int> $b
     *
     * @return array<int, int>
     */
    private static function subtractLow(array $a, array $b): array
    {
        $base = self::BASE;
        $borrow = 0;
        foreach ($b as $i => $bi) {
            $t = ($a[$i] ?? 0) - $bi - $borrow;
            if ($t < 0) {
                $b[$i] = $t + $base;
                $borrow = 1;
            } else {
                $b[$i] = $t;
                $borrow = 0;
            }
        }

        return self::trim($b);
    }

    /**
     * self::powmod() with a modulus of at most INT_MODULUS_MAX.
     *
     * @param array<int, int> $base
     * @param string $exponent [1-9][0-9]* or ''
     */
    private static function powmodInt(array $base, string $exponent, int $modulus): int
    {
        $x = 0;
        for ($i = count($base) - 1; $i >= 0; --$i) {
            // Below INT_MODULUS_MAX * BASE, which fits in an int
            $x = ($x * self::BASE + $base[$i]) % $modulus;
        }

        $powers = [1 % $modulus, $x];
        for ($i = 2; $i < 10; ++$i) {
            $powers[] = $powers[$i - 1] * $x % $modulus;
        }

        $result = 1 % $modulus;
        $length = strlen($exponent);
        for ($i = 0; $i < $length; ++$i) {
            if ($i > 0) {
                $square = $result * $result % $modulus;
                $fifth = $square * $square % $modulus * $result % $modulus;
                $result = $fifth * $fifth % $modulus;
            }
            $result = $result * $powers[ord($exponent[$i]) - 48] % $modulus;
        }

        return $result;
    }

    /**
     * The value of an array of at most two limbs.
     *
     * @param array<int, int> $a
     */
    private static function limbsValue(array $a): int
    {
        return count($a) === 1 ? $a[0] : $a[1] * self::BASE + $a[0];
    }

    /**
     * @param string $digits [0-9]+
     *
     * @return array<int, int>
     */
    private static function fromDigits(string $digits): array
    {
        $digits = ltrim($digits, '0');
        $length = strlen($digits);
        if ($length === 0) {
            return [0];
        }

        $pad = (self::DIGITS - $length % self::DIGITS) % self::DIGITS;
        $chunks = str_split(str_repeat('0', $pad).$digits, self::DIGITS);
        $limbs = [];
        for ($i = count($chunks) - 1; $i >= 0; --$i) {
            $limbs[] = (int) $chunks[$i];
        }

        return $limbs;
    }

    /**
     * @param array<int, int> $limbs
     *
     * @return string (0|[1-9][0-9]*)
     */
    private static function toDigits(array $limbs): string
    {
        $count = count($limbs);
        if ($count === 1) {
            return (string) $limbs[0];
        }

        $limbs = array_reverse($limbs);
        $top = array_shift($limbs);

        return $top.vsprintf(str_repeat('%0'.self::DIGITS.'d', $count - 1), $limbs);
    }

    /**
     * Remove the zero limbs at the top, keeping at least one limb.
     *
     * @param array<int, int> $a
     *
     * @return array<int, int>
     */
    private static function trim(array $a): array
    {
        $count = count($a);
        while ($count > 1 && $a[$count - 1] === 0) {
            array_pop($a);
            --$count;
        }

        return $a;
    }

    /**
     * @param array<int, int> $a
     * @param array<int, int> $b
     *
     * @return array<int, int>
     */
    private static function mul(array $a, array $b): array
    {
        $countA = count($a);
        $countB = count($b);
        if ($countA < $countB) {
            [$a, $b, $countA, $countB] = [$b, $a, $countB, $countA];
        }
        if ($countB < self::KARATSUBA_LIMBS) {
            return self::mulSchoolbook($a, $b);
        }

        if (2 * $countB <= $countA) {
            // Unbalanced operands: multiply the pieces of $a of the size of $b
            $result = array_fill(0, $countA + $countB, 0);
            for ($offset = 0; $offset < $countA; $offset += $countB) {
                self::addShifted($result, self::mul(self::trim(array_slice($a, $offset, $countB)), $b), $offset);
            }

            return self::trim($result);
        }

        // Karatsuba: with a = a1 * B^m + a0 and b = b1 * B^m + b0,
        // a * b = z2 * B^2m + ((a0 + a1)(b0 + b1) - z2 - z0) * B^m + z0
        // where z2 = a1 * b1 and z0 = a0 * b0. $countB > $countA / 2 >= $m, so $b1 is not empty.
        $m = $countA >> 1;
        $a0 = self::trim(array_slice($a, 0, $m));
        $a1 = array_slice($a, $m);
        $b0 = self::trim(array_slice($b, 0, $m));
        $b1 = array_slice($b, $m);

        $z0 = self::mul($a0, $b0);
        $z2 = self::mul($a1, $b1);
        $z1 = self::subtract(self::subtract(self::mul(self::add($a0, $a1), self::add($b0, $b1)), $z0), $z2);

        return self::combineKaratsuba($z0, $z1, $z2, $m, $countA + $countB);
    }

    /**
     * $a * $a.
     *
     * @param array<int, int> $a
     *
     * @return array<int, int>
     */
    private static function square(array $a): array
    {
        $count = count($a);
        if ($count < self::KARATSUBA_LIMBS) {
            return self::squareSchoolbook($a);
        }

        $m = $count >> 1;
        $a0 = self::trim(array_slice($a, 0, $m));
        $a1 = array_slice($a, $m);

        $z0 = self::square($a0);
        $z2 = self::square($a1);
        $z1 = self::subtract(self::subtract(self::square(self::add($a0, $a1)), $z0), $z2);

        return self::combineKaratsuba($z0, $z1, $z2, $m, 2 * $count);
    }

    /**
     * z2 * B^2m + z1 * B^m + z0.
     *
     * @param array<int, int> $z0
     * @param array<int, int> $z1
     * @param array<int, int> $z2
     * @param int $length the number of limbs of the product, at most
     *
     * @return array<int, int>
     */
    private static function combineKaratsuba(array $z0, array $z1, array $z2, int $m, int $length): array
    {
        // One extra limb for the carries of the intermediate sums
        $result = array_fill(0, $length + 1, 0);
        self::addShifted($result, $z0, 0);
        self::addShifted($result, $z1, $m);
        self::addShifted($result, $z2, 2 * $m);

        return self::trim($result);
    }

    /**
     * Schoolbook multiplication, with the carries of MUL_ROWS rows done in one pass.
     *
     * @param array<int, int> $a the longer operand
     * @param array<int, int> $b
     *
     * @return array<int, int>
     */
    private static function mulSchoolbook(array $a, array $b): array
    {
        $countA = count($a);
        $countB = count($b);
        $length = $countA + $countB;
        $result = array_fill(0, $length, 0);
        $rows = 0;
        for ($i = 0; $i < $countB; ++$i) {
            $bi = $b[$i];
            if ($bi !== 0) {
                $k = $i;
                foreach ($a as $aj) {
                    $result[$k++] += $aj * $bi;
                }
            }
            if (++$rows === self::MUL_ROWS || $i === $countB - 1) {
                // Rows $i - $rows + 1 .. $i wrote cells from $i - $rows + 1 to $i + $countA - 1.
                self::carry($result, $i - $rows + 1, $i + $countA);
                $rows = 0;
            }
        }

        return self::trim($result);
    }

    /**
     * Schoolbook squaring: each product of two different limbs is computed once and
     * doubled, which halves the multiplications.
     *
     * @param array<int, int> $a
     *
     * @return array<int, int>
     */
    private static function squareSchoolbook(array $a): array
    {
        $count = count($a);
        $result = array_fill(0, 2 * $count, 0);
        $rows = 0;
        for ($i = 0; $i < $count; ++$i) {
            $ai = $a[$i];
            if ($ai !== 0) {
                $result[2 * $i] += $ai * $ai;
                $twice = 2 * $ai;
                $k = 2 * $i + 1;
                for ($j = $i + 1; $j < $count; ++$j) {
                    $result[$k++] += $twice * $a[$j];
                }
            }
            if (++$rows === self::SQUARE_ROWS || $i === $count - 1) {
                // Rows $i - $rows + 1 .. $i wrote cells from 2 * ($i - $rows + 1) to $i + $count - 1.
                self::carry($result, 2 * ($i - $rows + 1), $i + $count);
                $rows = 0;
            }
        }

        return self::trim($result);
    }

    /**
     * Carry the cells from $from up, so that every cell is below BASE again.
     *
     * The cells below $from must already be below BASE, and so must the cells from
     * $end up, apart from the carries they receive.
     *
     * @param array<int, int> $cells
     */
    private static function carry(array &$cells, int $from, int $end): void
    {
        $base = self::BASE;
        $length = count($cells);
        $carry = 0;
        for ($k = $from; $k < $length; ++$k) {
            $t = $cells[$k] + $carry;
            if ($t < $base) {
                $cells[$k] = $t;
                $carry = 0;
                if ($k >= $end) {
                    return;
                }

                continue;
            }
            $carry = intdiv($t, $base);
            $cells[$k] = $t - $carry * $base;
        }
    }

    /**
     * $r += $x * BASE^$shift, where $r has room for the sum.
     *
     * @param array<int, int> $r
     * @param array<int, int> $x
     */
    private static function addShifted(array &$r, array $x, int $shift): void
    {
        $base = self::BASE;
        $carry = 0;
        $k = $shift;
        foreach ($x as $xi) {
            $t = $r[$k] + $xi + $carry;
            if ($t >= $base) {
                $r[$k++] = $t - $base;
                $carry = 1;
            } else {
                $r[$k++] = $t;
                $carry = 0;
            }
        }
        while ($carry === 1) {
            $t = $r[$k] + 1;
            if ($t >= $base) {
                $r[$k++] = 0;
            } else {
                $r[$k] = $t;
                $carry = 0;
            }
        }
    }

    /**
     * @param array<int, int> $a
     * @param array<int, int> $b
     *
     * @return array<int, int>
     */
    private static function add(array $a, array $b): array
    {
        if (count($a) < count($b)) {
            [$a, $b] = [$b, $a];
        }
        $a[] = 0;
        self::addShifted($a, $b, 0);

        return self::trim($a);
    }

    /**
     * $a - $b for $a >= $b.
     *
     * @param array<int, int> $a
     * @param array<int, int> $b
     *
     * @return array<int, int>
     */
    private static function subtract(array $a, array $b): array
    {
        $base = self::BASE;
        $borrow = 0;
        foreach ($b as $i => $bi) {
            $t = $a[$i] - $bi - $borrow;
            if ($t < 0) {
                $a[$i] = $t + $base;
                $borrow = 1;
            } else {
                $a[$i] = $t;
                $borrow = 0;
            }
        }
        for ($i = count($b); $borrow === 1; ++$i) {
            $t = $a[$i] - 1;
            if ($t < 0) {
                $a[$i] = $t + $base;
            } else {
                $a[$i] = $t;
                $borrow = 0;
            }
        }

        return self::trim($a);
    }

    /**
     * $a * $d for 0 < $d < BASE, with one more limb at the top (which may be zero).
     *
     * @param array<int, int> $a
     *
     * @return array<int, int>
     */
    private static function mulSmall(array $a, int $d): array
    {
        $base = self::BASE;
        $carry = 0;
        foreach ($a as $i => $ai) {
            $t = $ai * $d + $carry;
            $carry = intdiv($t, $base);
            $a[$i] = $t - $carry * $base;
        }
        $a[] = $carry;

        return $a;
    }

    /**
     * The quotient and remainder of $a / $d for 0 < $d < BASE.
     *
     * @param array<int, int> $a
     *
     * @return array{0: array<int, int>, 1: int}
     */
    private static function divSmall(array $a, int $d): array
    {
        $base = self::BASE;
        $remainder = 0;
        for ($i = count($a) - 1; $i >= 0; --$i) {
            $t = $remainder * $base + $a[$i];
            $q = intdiv($t, $d);
            $a[$i] = $q;
            $remainder = $t - $q * $d;
        }

        return [self::trim($a), $remainder];
    }

    /**
     * The quotient and remainder of $u / $v, by Knuth's Algorithm D (TAOCP vol. 2, 4.3.1).
     * $v must not be zero.
     *
     * @param array<int, int> $u
     * @param array<int, int> $v
     *
     * @return array{0: array<int, int>, 1: array<int, int>}
     */
    private static function divmod(array $u, array $v): array
    {
        $n = count($v);
        if ($n === 1) {
            [$quotient, $remainder] = self::divSmall($u, $v[0]);

            return [$quotient, [$remainder]];
        }
        if (self::compare($u, $v) < 0) {
            return [[0], $u];
        }

        $base = self::BASE;
        // D1: scale both so that the top limb of $v is at least BASE / 2, which keeps
        // the estimate of each quotient limb at most 2 above the true one.
        $d = intdiv($base, $v[$n - 1] + 1);
        $m = count($u) - $n;
        $u = self::mulSmall($u, $d);
        if ($d !== 1) {
            $v = array_slice(self::mulSmall($v, $d), 0, $n);
        }
        $vTop = $v[$n - 1];
        $vNext = $v[$n - 2];
        $quotient = array_fill(0, $m + 1, 0);

        for ($j = $m; $j >= 0; --$j) {
            // D3: estimate the quotient limb from the top two limbs, and correct it with the third
            $num = $u[$j + $n] * $base + $u[$j + $n - 1];
            $qhat = intdiv($num, $vTop);
            $rhat = $num - $qhat * $vTop;
            while ($qhat >= $base || $qhat * $vNext > $rhat * $base + $u[$j + $n - 2]) {
                --$qhat;
                $rhat += $vTop;
                if ($rhat >= $base) {
                    break;
                }
            }
            if ($qhat === 0) {
                continue;
            }

            // D4: subtract $qhat * $v from the current part of $u
            $borrow = 0;
            $k = $j;
            foreach ($v as $vi) {
                $p = $qhat * $vi + $borrow;
                $borrow = intdiv($p, $base);
                $t = $u[$k] - ($p - $borrow * $base);
                if ($t < 0) {
                    $t += $base;
                    ++$borrow;
                }
                $u[$k++] = $t;
            }
            $t = $u[$k] - $borrow;
            if ($t >= 0) {
                $u[$k] = $t;
            } else {
                // D6: the estimate was one too large (rare), so add $v back
                --$qhat;
                $carry = 0;
                $k = $j;
                foreach ($v as $vi) {
                    $s = $u[$k] + $vi + $carry;
                    if ($s >= $base) {
                        $u[$k++] = $s - $base;
                        $carry = 1;
                    } else {
                        $u[$k++] = $s;
                        $carry = 0;
                    }
                }
                // The sum is below $v, so the top limb becomes zero
                $u[$k] = $t + $carry;
            }
            $quotient[$j] = $qhat;
        }

        // D8: the remainder is the bottom $n limbs of $u, unscaled
        [$remainder] = self::divSmall(array_slice($u, 0, $n), $d);

        return [self::trim($quotient), $remainder];
    }

    /**
     * @param array<int, int> $a
     * @param array<int, int> $b
     */
    private static function compare(array $a, array $b): int
    {
        $countA = count($a);
        $countB = count($b);
        if ($countA !== $countB) {
            return $countA <=> $countB;
        }
        for ($i = $countA - 1; $i >= 0; --$i) {
            if ($a[$i] !== $b[$i]) {
                return $a[$i] <=> $b[$i];
            }
        }

        return 0;
    }

    /**
     * floor(sqrt($n)) by Newton's method.
     *
     * @param array<int, int> $n
     *
     * @return array<int, int>
     */
    private static function isqrt(array $n): array
    {
        $count = count($n);
        if ($count <= 2) {
            // Below BASE^2, which fits in an int; the float root is corrected to the exact one.
            $value = self::limbsValue($n);
            $root = (int) sqrt((float) $value);
            while ($root * $root > $value) {
                --$root;
            }
            while (($root + 1) * ($root + 1) <= $value) {
                ++$root;
            }

            return [$root];
        }

        // Start from above with the root of the top limbs: with s = isqrt(floor(n / B^2h)),
        // (s + 1) * B^h > sqrt(n), and its relative error is about 1 / s. From above,
        // x' = floor((x + floor(n / x)) / 2) decreases to floor(sqrt(n)) and then stops
        // decreasing, and since the error is squared at each step, a few steps are enough.
        $h = max(1, $count >> 2);
        $x = array_merge(array_fill(0, $h, 0), self::add(self::isqrt(array_slice($n, 2 * $h)), [1]));
        while (true) {
            [$quotient] = self::divmod($n, $x);
            [$y] = self::divSmall(self::add($x, $quotient), 2);
            if (self::compare($y, $x) >= 0) {
                return $x;
            }
            $x = $y;
        }
    }
}
