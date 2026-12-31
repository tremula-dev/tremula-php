<?php

declare(strict_types=1);

namespace Tremula;

use Tremula\Exception\ProtocolException;

/**
 * Self-contained restricted RFC 8949 CBOR encoder and decoder matching Tremula's wire profile.
 *
 * Supported types:
 * - null (0xf6; also accepts undefined 0xf7 as null on decode)
 * - bool (0xf4 / 0xf5)
 * - int64 (major 0: 0..2^63-1, major 1: -2^63..-1)
 * - float64 (encodes IEEE 754 double 0xfb; decodes half 0xf9, single 0xfa, double 0xfb)
 * - Bytes (major 2, definite length)
 * - string (major 3, UTF-8, definite length)
 * - list array (major 4, definite length)
 * - map array / stdClass (major 5, definite length, UTF-8 text keys)
 * - TremulaSet (tag 258 wrapping CBOR array)
 * - DateTimeImmutable UTC (tag 0 RFC 3339 string; also accepts tag 1 epoch seconds on decode)
 */
final class Cbor
{
    public const MAX_DEPTH = 1024;

    private const MAJOR_UINT = 0;
    private const MAJOR_NEGINT = 1;
    private const MAJOR_BYTES = 2;
    private const MAJOR_TEXT = 3;
    private const MAJOR_ARRAY = 4;
    private const MAJOR_MAP = 5;
    private const MAJOR_TAG = 6;
    private const MAJOR_SIMPLE = 7;

    private const SIMPLE_FALSE = 0xf4;
    private const SIMPLE_TRUE = 0xf5;
    private const SIMPLE_NULL = 0xf6;
    private const SIMPLE_UNDEFINED = 0xf7;
    private const SIMPLE_F16 = 0xf9;
    private const SIMPLE_F32 = 0xfa;
    private const SIMPLE_F64 = 0xfb;

    private const TAG_DATETIME = 0;
    private const TAG_EPOCH = 1;
    private const TAG_SET = 258;

    private const RFC3339_REGEX = '/^(\d{4}-\d{2}-\d{2})[Tt](\d{2}:\d{2}:\d{2})(?:\.(\d+))?([Zz]|[+-]\d{2}:\d{2})$/';

    public static function encode(mixed $value): string
    {
        $out = '';
        self::writeValue($out, $value, self::MAX_DEPTH);

        return $out;
    }

    public static function encodeRequest(Request $request): string
    {
        $arity = $request->arity();
        $out = self::encodeHead(self::MAJOR_ARRAY, $arity);
        self::writeText($out, $request->op);

        if ($arity > 1) {
            if ($request->path instanceof Bytes) {
                self::writeBytes($out, $request->path->getData());
            } elseif (is_string($request->path)) {
                self::writeText($out, $request->path);
            } else {
                $out .= "\xf6";
            }
        }

        if ($arity > 2) {
            self::writeValue($out, $request->value, self::MAX_DEPTH);
        }

        if ($arity > 3) {
            if ($request->opts === null) {
                $out .= "\xf6";
            } else {
                self::writeMap($out, $request->opts, self::MAX_DEPTH);
            }
        }

        return $out;
    }

    public static function decode(string $bytes, int $maxDepth = self::MAX_DEPTH): mixed
    {
        $len = strlen($bytes);
        if ($len === 0) {
            throw new ProtocolException('Empty CBOR payload');
        }

        $pos = 0;
        $value = self::readValue($bytes, $pos, $len, $maxDepth);

        if ($pos !== $len) {
            $extra = $len - $pos;
            throw new ProtocolException("Trailing {$extra} byte(s) after CBOR root value");
        }

        return $value;
    }

    private static function writeValue(string &$out, mixed $value, int $depth): void
    {
        if ($depth < 0) {
            throw new ProtocolException('CBOR value exceeds maximum nesting depth');
        }

        if ($value === null) {
            $out .= "\xf6";

            return;
        }

        if (is_bool($value)) {
            $out .= $value ? "\xf5" : "\xf4";

            return;
        }

        if (is_int($value)) {
            if ($value >= 0) {
                $out .= self::encodeHead(self::MAJOR_UINT, $value);
            } else {
                // -1 - PHP_INT_MIN === PHP_INT_MAX (avoids float overflow on negation)
                $out .= self::encodeHead(self::MAJOR_NEGINT, -1 - $value);
            }

            return;
        }

        if (is_float($value)) {
            $out .= "\xfb" . pack('E', $value);

            return;
        }

        if (is_string($value)) {
            self::writeText($out, $value);

            return;
        }

        if ($value instanceof Bytes) {
            self::writeBytes($out, $value->getData());

            return;
        }

        if ($value instanceof TremulaSet) {
            $items = $value->toArray();
            $out .= "\xd9\x01\x02"; // Tag 258
            $out .= self::encodeHead(self::MAJOR_ARRAY, count($items));
            foreach ($items as $item) {
                self::writeValue($out, $item, $depth - 1);
            }

            return;
        }

        if ($value instanceof \DateTimeInterface) {
            $utc = \DateTimeImmutable::createFromInterface($value)->setTimezone(new \DateTimeZone('UTC'));
            $formatted = $utc->format('Y-m-d\TH:i:s.u') . '000Z';
            $out .= "\xc0"; // Tag 0
            self::writeText($out, $formatted);

            return;
        }

        if ($value instanceof Identity) {
            $out .= $value->cbor;

            return;
        }

        if ($value instanceof Request) {
            $out .= self::encodeRequest($value);

            return;
        }

        if (is_array($value)) {
            if (array_is_list($value)) {
                $out .= self::encodeHead(self::MAJOR_ARRAY, count($value));
                foreach ($value as $item) {
                    self::writeValue($out, $item, $depth - 1);
                }
            } else {
                self::writeMap($out, $value, $depth);
            }

            return;
        }

        if ($value instanceof \stdClass) {
            self::writeMap($out, get_object_vars($value), $depth);

            return;
        }

        throw new ProtocolException('Unsupported PHP value type for CBOR encoding: ' . get_debug_type($value));
    }

    /**
     * @param array<int|string, mixed> $map
     */
    private static function writeMap(string &$out, array $map, int $depth): void
    {
        $out .= self::encodeHead(self::MAJOR_MAP, count($map));
        foreach ($map as $key => $val) {
            self::writeText($out, (string) $key);
            self::writeValue($out, $val, $depth - 1);
        }
    }

    private static function writeText(string &$out, string $text): void
    {
        if (preg_match('//u', $text) !== 1) {
            throw new ProtocolException('CBOR text string is not valid UTF-8');
        }
        $out .= self::encodeHead(self::MAJOR_TEXT, strlen($text)) . $text;
    }

    private static function writeBytes(string &$out, string $data): void
    {
        $out .= self::encodeHead(self::MAJOR_BYTES, strlen($data)) . $data;
    }

    private static function encodeHead(int $major, int $value): string
    {
        $prefix = $major << 5;
        if ($value < 24) {
            return chr($prefix | $value);
        }
        if ($value <= 0xff) {
            return chr($prefix | 24) . chr($value);
        }
        if ($value <= 0xffff) {
            return chr($prefix | 25) . pack('n', $value);
        }
        if ($value <= 0xffffffff) {
            return chr($prefix | 26) . pack('N', $value);
        }

        return chr($prefix | 27) . pack('J', $value);
    }

    private static function readValue(string $buf, int &$pos, int $len, int $depth): mixed
    {
        if ($pos >= $len) {
            throw new ProtocolException('Truncated CBOR payload');
        }

        $initial = ord($buf[$pos++]);
        $major = $initial >> 5;
        $ai = $initial & 0x1f;

        return match ($major) {
            self::MAJOR_UINT => self::readInt64Arg($buf, $pos, $len, $ai, false),
            self::MAJOR_NEGINT => -1 - self::readInt64Arg($buf, $pos, $len, $ai, true),
            self::MAJOR_BYTES => new Bytes(self::readRawBytes($buf, $pos, $len, $ai)),
            self::MAJOR_TEXT => self::readText($buf, $pos, $len, $ai),
            self::MAJOR_ARRAY => self::readArray($buf, $pos, $len, $ai, $depth),
            self::MAJOR_MAP => self::readMap($buf, $pos, $len, $ai, $depth),
            self::MAJOR_TAG => self::readTag($buf, $pos, $len, $ai, $depth),
            self::MAJOR_SIMPLE => self::readSimple($buf, $pos, $len, $initial),
        };
    }

    /**
     * Reads an unsigned CBOR argument that MUST fit in signed int64 (0..PHP_INT_MAX).
     */
    private static function readInt64Arg(string $buf, int &$pos, int $len, int $ai, bool $isNeg): int
    {
        if ($ai < 24) {
            return $ai;
        }
        if ($ai === 24) {
            if ($pos + 1 > $len) {
                throw new ProtocolException('Truncated CBOR 1-byte argument');
            }

            return ord($buf[$pos++]);
        }
        if ($ai === 25) {
            if ($pos + 2 > $len) {
                throw new ProtocolException('Truncated CBOR 2-byte argument');
            }
            $u = unpack('nval', substr($buf, $pos, 2));
            $pos += 2;

            return (int) $u['val'];
        }
        if ($ai === 26) {
            if ($pos + 4 > $len) {
                throw new ProtocolException('Truncated CBOR 4-byte argument');
            }
            $u = unpack('Nval', substr($buf, $pos, 4));
            $pos += 4;

            return (int) $u['val'];
        }
        if ($ai === 27) {
            if ($pos + 8 > $len) {
                throw new ProtocolException('Truncated CBOR 8-byte argument');
            }
            // Reject unsigned values > PHP_INT_MAX (bit 63 set) cleanly
            if ((ord($buf[$pos]) & 0x80) !== 0) {
                throw new ProtocolException($isNeg
                    ? 'CBOR negative integer exceeds int64 range'
                    : 'CBOR unsigned integer exceeds int64 range');
            }
            $u = unpack('Jval', substr($buf, $pos, 8));
            $pos += 8;

            return (int) $u['val'];
        }
        if ($ai === 31) {
            throw new ProtocolException('Indefinite-length CBOR items are not supported');
        }

        throw new ProtocolException("Invalid CBOR additional info: {$ai}");
    }

    private static function readLength(string $buf, int &$pos, int $len, int $ai, int $minItemBytes = 1): int
    {
        $count = self::readInt64Arg($buf, $pos, $len, $ai, false);
        $remaining = $len - $pos;
        if ($count > intdiv($remaining, $minItemBytes)) {
            throw new ProtocolException('Truncated CBOR payload');
        }

        return $count;
    }

    private static function readRawBytes(string $buf, int &$pos, int $len, int $ai): string
    {
        $n = self::readLength($buf, $pos, $len, $ai, 1);
        $slice = substr($buf, $pos, $n);
        $pos += $n;

        return $slice;
    }

    private static function readText(string $buf, int &$pos, int $len, int $ai): string
    {
        $str = self::readRawBytes($buf, $pos, $len, $ai);
        if (preg_match('//u', $str) !== 1) {
            throw new ProtocolException('Invalid UTF-8 in CBOR text string');
        }

        return $str;
    }

    /**
     * @return list<mixed>
     */
    private static function readArray(string $buf, int &$pos, int $len, int $ai, int $depth): array
    {
        if ($depth <= 0) {
            throw new ProtocolException('CBOR payload is nested too deeply');
        }
        $count = self::readLength($buf, $pos, $len, $ai, 1);
        $items = [];
        for ($i = 0; $i < $count; $i++) {
            $items[] = self::readValue($buf, $pos, $len, $depth - 1);
        }

        return $items;
    }

    /**
     * @return array<string, mixed>
     */
    private static function readMap(string $buf, int &$pos, int $len, int $ai, int $depth): array
    {
        if ($depth <= 0) {
            throw new ProtocolException('CBOR payload is nested too deeply');
        }
        $count = self::readLength($buf, $pos, $len, $ai, 2);
        $map = [];
        $seen = [];
        for ($i = 0; $i < $count; $i++) {
            if ($pos >= $len) {
                throw new ProtocolException('Truncated CBOR map key');
            }
            $keyInit = ord($buf[$pos++]);
            if (($keyInit >> 5) !== self::MAJOR_TEXT) {
                throw new ProtocolException('CBOR map keys must be text strings');
            }
            $key = self::readText($buf, $pos, $len, $keyInit & 0x1f);
            $seenKey = 'k:' . $key;
            if (isset($seen[$seenKey])) {
                throw new ProtocolException("Duplicate CBOR map key: {$key}");
            }
            $seen[$seenKey] = true;
            $map[$key] = self::readValue($buf, $pos, $len, $depth - 1);
        }

        return $map;
    }

    private static function readTag(string $buf, int &$pos, int $len, int $ai, int $depth): mixed
    {
        if ($depth <= 0) {
            throw new ProtocolException('CBOR payload is nested too deeply');
        }

        // For 8-byte tags with bit 63 set, no supported tag matches anyway.
        if ($ai === 27 && $pos + 8 <= $len && (ord($buf[$pos]) & 0x80) !== 0) {
            throw new ProtocolException('Unsupported CBOR tag');
        }

        $tag = self::readInt64Arg($buf, $pos, $len, $ai, false);

        if ($tag === self::TAG_DATETIME) {
            if ($pos >= $len) {
                throw new ProtocolException('Truncated CBOR datetime tag');
            }
            $init = ord($buf[$pos++]);
            if (($init >> 5) !== self::MAJOR_TEXT) {
                throw new ProtocolException('CBOR tag 0 requires a text string');
            }
            $str = self::readText($buf, $pos, $len, $init & 0x1f);

            return self::parseRfc3339($str);
        }

        if ($tag === self::TAG_EPOCH) {
            $epoch = self::readValue($buf, $pos, $len, $depth - 1);
            if (is_int($epoch)) {
                return (new \DateTimeImmutable('@' . $epoch))->setTimezone(new \DateTimeZone('UTC'));
            }
            if (is_float($epoch)) {
                if (!is_finite($epoch)) {
                    throw new ProtocolException('CBOR epoch time must be finite');
                }
                $sec = (int) floor($epoch);
                $usec = (int) round(($epoch - $sec) * 1_000_000);
                if ($usec >= 1_000_000) {
                    $sec++;
                    $usec -= 1_000_000;
                } elseif ($usec < 0) {
                    $sec--;
                    $usec += 1_000_000;
                }
                $formatted = sprintf('%d.%06d', $sec, $usec);
                $dt = \DateTimeImmutable::createFromFormat('U.u', $formatted, new \DateTimeZone('UTC'));
                if ($dt === false) {
                    throw new ProtocolException('CBOR epoch time is out of range');
                }

                return $dt->setTimezone(new \DateTimeZone('UTC'));
            }

            throw new ProtocolException('CBOR tag 1 requires an integer or float');
        }

        if ($tag === self::TAG_SET) {
            if ($pos >= $len) {
                throw new ProtocolException('Truncated CBOR set tag');
            }
            $init = ord($buf[$pos++]);
            if (($init >> 5) !== self::MAJOR_ARRAY) {
                throw new ProtocolException('CBOR set tag 258 requires an array');
            }
            $items = self::readArray($buf, $pos, $len, $init & 0x1f, $depth - 1);

            return new TremulaSet($items);
        }

        throw new ProtocolException("Unsupported CBOR tag: {$tag}");
    }

    private static function readSimple(string $buf, int &$pos, int $len, int $initial): mixed
    {
        if ($initial === self::SIMPLE_FALSE) {
            return false;
        }
        if ($initial === self::SIMPLE_TRUE) {
            return true;
        }
        if ($initial === self::SIMPLE_NULL || $initial === self::SIMPLE_UNDEFINED) {
            return null;
        }
        if ($initial === self::SIMPLE_F16) {
            if ($pos + 2 > $len) {
                throw new ProtocolException('Truncated CBOR float16');
            }
            $u = unpack('nval', substr($buf, $pos, 2));
            $pos += 2;

            return self::decodeFloat16((int) $u['val']);
        }
        if ($initial === self::SIMPLE_F32) {
            if ($pos + 4 > $len) {
                throw new ProtocolException('Truncated CBOR float32');
            }
            $u = unpack('Gval', substr($buf, $pos, 4));
            $pos += 4;

            return (float) $u['val'];
        }
        if ($initial === self::SIMPLE_F64) {
            if ($pos + 8 > $len) {
                throw new ProtocolException('Truncated CBOR float64');
            }
            $u = unpack('Eval', substr($buf, $pos, 8));
            $pos += 8;

            return (float) $u['val'];
        }

        throw new ProtocolException(sprintf('Unsupported CBOR simple value: 0x%02x', $initial));
    }

    private static function decodeFloat16(int $bits): float
    {
        $sign = ($bits & 0x8000) !== 0;
        $exp = ($bits >> 10) & 0x1f;
        $mant = $bits & 0x03ff;

        if ($exp === 0) {
            $val = $mant === 0 ? 0.0 : $mant * (2.0 ** -24);
        } elseif ($exp === 31) {
            $val = $mant === 0 ? INF : NAN;
        } else {
            $val = (1024 + $mant) * (2.0 ** ($exp - 25));
        }

        return $sign ? -$val : $val;
    }

    private static function parseRfc3339(string $str): \DateTimeImmutable
    {
        if (preg_match(self::RFC3339_REGEX, $str, $m) !== 1) {
            throw new ProtocolException("Invalid RFC 3339 datetime: {$str}");
        }

        $date = $m[1];
        $time = $m[2];
        $frac = $m[3];
        $tz = strtoupper($m[4]);

        if ($frac !== '') {
            // PHP DateTimeImmutable supports microsecond (6-digit) precision.
            $frac6 = str_pad(substr($frac, 0, 6), 6, '0');
            $normalized = "{$date}T{$time}.{$frac6}{$tz}";
            $dt = \DateTimeImmutable::createFromFormat('Y-m-d\TH:i:s.uP', $normalized);
        } else {
            $normalized = "{$date}T{$time}{$tz}";
            $dt = \DateTimeImmutable::createFromFormat('Y-m-d\TH:i:sP', $normalized);
        }

        if ($dt === false) {
            throw new ProtocolException("Invalid RFC 3339 datetime: {$str}");
        }

        return $dt->setTimezone(new \DateTimeZone('UTC'));
    }
}
