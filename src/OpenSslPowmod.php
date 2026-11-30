<?php

/**
 * Modular exponentiation with OpenSSL.
 *
 * PHP version 8.1+
 *
 * @license   http://www.opensource.org/licenses/mit-license.html  MIT License
 */

namespace bcmath_compat;

/**
 * $base ** $exponent mod $modulus computed by OpenSSL, as an RSA encryption without
 * padding with the public key ($modulus, $exponent) (#127).
 *
 * BCMath uses this class when GMP is not available and ext-openssl is, since OpenSSL's
 * modular exponentiation is much faster than the one on decimal limbs (see
 * BCMath::OPENSSL_POWMOD_MIN_DIGITS). phpseclib's OpenSSL engine uses the same method.
 *
 * @internal
 */
final class OpenSslPowmod
{
    /** OpenSSL refuses a longer modulus (OPENSSL_RSA_MAX_MODULUS_BITS). */
    private const MAX_MODULUS_BITS = 16384;

    /**
     * Above this length of the modulus, OpenSSL refuses an exponent longer than
     * MAX_LARGE_EXPONENT_BITS (OPENSSL_RSA_SMALL_MODULUS_BITS and OPENSSL_RSA_MAX_PUBEXP_BITS).
     */
    private const SMALL_MODULUS_BITS = 3072;

    private const MAX_LARGE_EXPONENT_BITS = 64;

    /** AlgorithmIdentifier of rsaEncryption (OID 1.2.840.113549.1.1.1 with NULL parameters) */
    private const RSA_ENCRYPTION = "\x30\x0d\x06\x09\x2a\x86\x48\x86\xf7\x0d\x01\x01\x01\x05\x00";

    /**
     * $base ** $exponent mod $modulus, or null when OpenSSL is not available or does not
     * take these numbers.
     *
     * OpenSSL takes an odd modulus of at most MAX_MODULUS_BITS and an exponent below the
     * modulus, of at most MAX_LARGE_EXPONENT_BITS above SMALL_MODULUS_BITS. A longer
     * exponent is split into chunks of the bits that OpenSSL takes, as
     * x^e = (x^high)^(2^k) * x^low with low < 2^k. A failure is returned as null.
     *
     * @param string $base [0-9]+
     * @param string $exponent [0-9]+, above zero
     * @param string $modulus [0-9]+, greater than 1
     *
     * @return null|string (0|[1-9][0-9]*)
     */
    public static function powmod(string $base, string $exponent, string $modulus): ?string
    {
        if (!\extension_loaded('openssl') || (\ord($modulus[\strlen($modulus) - 1]) & 1) === 0) {
            return null;
        }

        $n = DecimalLimbs::toBytes($modulus);
        $modulusBits = self::bitLength($n);
        if ($modulusBits > self::MAX_MODULUS_BITS) {
            return null;
        }
        // 2^$chunkBits is below the modulus, which is odd and so not a power of 2, and has
        // at most MAX_LARGE_EXPONENT_BITS bits for a large modulus: OpenSSL takes it and
        // any chunk of $chunkBits bits as the exponent
        $chunkBits = $modulusBits > self::SMALL_MODULUS_BITS ? self::MAX_LARGE_EXPONENT_BITS - 1 : $modulusBits - 1;
        $bits = DecimalLimbs::toBits($exponent);
        $length = \strlen($bits);
        $chunks = intdiv($length + $chunkBits - 1, $chunkBits);

        // The data is the base reduced modulo $modulus, as many bytes as $modulus
        $x = self::pad(DecimalLimbs::toBytes(DecimalLimbs::divide($base, $modulus)[1]), $n);
        $first = $length - ($chunks - 1) * $chunkBits;
        $result = self::encrypt($x, self::fromBits(substr($bits, 0, $first)), $n);
        $shift = self::fromBits('1'.str_repeat('0', $chunkBits));
        for ($i = $first; $i < $length && $result !== null; $i += $chunkBits) {
            $result = self::encrypt($result, $shift, $n);
            $chunk = ltrim(substr($bits, $i, $chunkBits), '0');
            if ($chunk !== '' && $result !== null) {
                $power = self::encrypt($x, self::fromBits($chunk), $n);
                $result = $power === null ? null : self::pad(DecimalLimbs::toBytes(DecimalLimbs::divide(
                    DecimalLimbs::multiply(DecimalLimbs::fromBytes($result), DecimalLimbs::fromBytes($power)),
                    $modulus
                )[1]), $n);
            }
        }

        return $result === null ? null : DecimalLimbs::fromBytes($result);
    }

    /**
     * $x ^ $e mod $n by an RSA encryption without padding, or null when OpenSSL fails.
     *
     * @param string $x the bytes of a number below $n, as many as those of $n
     * @param string $e the bytes of the exponent, without leading zero bytes
     * @param string $n the bytes of the modulus, without leading zero bytes
     *
     * @return null|string the bytes of the result, as many as those of $n
     */
    private static function encrypt(string $x, string $e, string $n): ?string
    {
        $result = null;
        $key = openssl_pkey_get_public(self::publicKey($n, $e));
        $ok = $key !== false && openssl_public_encrypt($x, $result, $key, OPENSSL_NO_PADDING);
        // PHP 8.1 leaves an error in the queue even on success, since it first tries to
        // read the PEM as a certificate
        self::clearErrors();

        return $ok && \is_string($result) ? $result : null;
    }

    /**
     * $bytes with leading zero bytes, as many bytes as $n.
     */
    private static function pad(string $bytes, string $n): string
    {
        return str_pad($bytes, \strlen($n), "\0", STR_PAD_LEFT);
    }

    /**
     * The bytes of the bits [1][01]*, without leading zero bytes.
     */
    private static function fromBits(string $bits): string
    {
        $bits = str_pad($bits, 8 * intdiv(\strlen($bits) + 7, 8), '0', STR_PAD_LEFT);
        $bytes = '';
        foreach (str_split($bits, 8) as $byte) {
            $bytes .= pack('C', bindec($byte));
        }

        return $bytes;
    }

    /**
     * The PEM of the SubjectPublicKeyInfo of the RSA public key ($n, $e).
     *
     * @param string $n the bytes of the modulus
     * @param string $e the bytes of the exponent
     */
    private static function publicKey(string $n, string $e): string
    {
        // RSAPublicKey ::= SEQUENCE { modulus INTEGER, publicExponent INTEGER }
        $rsaPublicKey = self::der(0x30, self::integer($n).self::integer($e));
        // SubjectPublicKeyInfo ::= SEQUENCE { algorithm, subjectPublicKey BIT STRING }
        $info = self::der(0x30, self::RSA_ENCRYPTION.self::der(0x03, "\0".$rsaPublicKey));

        return "-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode($info), 64, "\n")."-----END PUBLIC KEY-----\n";
    }

    /**
     * A DER INTEGER of a non-negative integer from its bytes without leading zero bytes.
     */
    private static function integer(string $bytes): string
    {
        // A set top bit would make it negative
        if ((\ord($bytes[0]) & 0x80) !== 0) {
            $bytes = "\0".$bytes;
        }

        return self::der(0x02, $bytes);
    }

    /**
     * A DER element: the tag, the length and the contents.
     */
    private static function der(int $tag, string $contents): string
    {
        $length = \strlen($contents);
        if ($length < 0x80) {
            return pack('CC', $tag, $length).$contents;
        }
        $lengthBytes = ltrim(pack('N', $length), "\0");

        return pack('CC', $tag, 0x80 | \strlen($lengthBytes)).$lengthBytes.$contents;
    }

    /**
     * The length in bits of an integer above zero from its bytes without leading zero bytes.
     */
    private static function bitLength(string $bytes): int
    {
        return 8 * \strlen($bytes) - 8 + \strlen(decbin(\ord($bytes[0])));
    }

    /**
     * Empty OpenSSL's error queue, so that openssl_error_string() does not return the
     * errors of the calls here.
     */
    private static function clearErrors(): void
    {
        while (openssl_error_string() !== false);
    }
}
