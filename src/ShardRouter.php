<?php

declare(strict_types=1);

namespace Tremula;

/**
 * FNV-1a 64-bit slot router matching Tremula's shard depth rules.
 *
 * Uses exact 32-bit half-word arithmetic (lo, hi) for unsigned 64-bit FNV-1a
 * multiplication so routing is 100% exact on 64-bit PHP without GMP/BCMath.
 */
final class ShardRouter
{
    public const DEFAULT_SLOTS = 256;

    // FNV-1a 64-bit offset basis: 0xcbf29ce484222325
    private const FNV_OFFSET_HI = 0xcbf29ce4;
    private const FNV_OFFSET_LO = 0x84222325;

    // FNV-1a 64-bit prime: 0x00000100000001b3
    private const FNV_PRIME_HI = 0x00000100;
    private const FNV_PRIME_LO = 0x000001b3;

    /** @var list<array{keys: list<string>, depth: int}> Sorted longest-prefix-first */
    private array $rules = [];

    /**
     * @param array<string, int> $rules Map of dotted prefix => shard depth
     */
    public function __construct(
        private readonly int $slotCount = self::DEFAULT_SLOTS,
        private readonly int $defaultDepth = 1,
        array $rules = [],
    ) {
        if ($slotCount < 1) {
            throw new \InvalidArgumentException('slotCount must be >= 1');
        }
        if ($defaultDepth < 1) {
            throw new \InvalidArgumentException('defaultDepth must be >= 1');
        }

        foreach ($rules as $prefix => $depth) {
            $this->setDepth($prefix, $depth);
        }
    }

    public function getSlotCount(): int
    {
        return $this->slotCount;
    }

    public function getDefaultDepth(): int
    {
        return $this->defaultDepth;
    }

    /**
     * @return array<string, int>
     */
    public function getRules(): array
    {
        $out = [];
        foreach ($this->rules as $rule) {
            $out[implode('.', $rule['keys'])] = $rule['depth'];
        }

        return $out;
    }

    public function setDepth(string $prefix, int $depth): void
    {
        if ($depth < 1) {
            throw new \InvalidArgumentException('Shard depth must be >= 1');
        }

        $keys = self::extractLeadingKeys($prefix);
        if ($keys === [] || implode('.', $keys) !== $prefix) {
            throw new \InvalidArgumentException("Shard rule prefix must consist of simple key segments: {$prefix}");
        }
        if ($depth < count($keys)) {
            throw new \InvalidArgumentException("Shard depth ({$depth}) cannot be smaller than prefix length (" . count($keys) . ')');
        }

        // Replace existing rule for the same prefix if present.
        $filtered = [];
        foreach ($this->rules as $rule) {
            if ($rule['keys'] !== $keys) {
                $filtered[] = $rule;
            }
        }
        $filtered[] = ['keys' => $keys, 'depth' => $depth];

        usort($filtered, static fn (array $a, array $b): int => count($b['keys']) <=> count($a['keys']));
        $this->rules = $filtered;
    }

    /**
     * Routes a path expression to a slot number (0..slotCount-1), or null if
     * the path must scatter across slots.
     */
    public function route(string $path): ?int
    {
        $keys = self::extractLeadingKeys($path);
        if ($keys === []) {
            return null;
        }

        $targetDepth = $this->depthFor($keys);
        if (count($keys) < $targetDepth) {
            return null;
        }

        $ownerKeys = array_slice($keys, 0, $targetDepth);
        $input = implode("\x00", $ownerKeys);

        return self::fnv1a64Mod($input, $this->slotCount);
    }

    /**
     * Extracts leading simple key segments ([A-Za-z0-9_-]+) separated by '.',
     * stopping before '[', '*', '..', '?', etc.
     *
     * @return list<string>
     */
    public static function extractLeadingKeys(string $path): array
    {
        $len = strlen($path);
        if ($len === 0 || $path === '.') {
            return [];
        }

        $keys = [];
        $pos = 0;

        while ($pos < $len) {
            $start = $pos;
            while ($pos < $len && self::isKeyByte($path[$pos])) {
                $pos++;
            }
            if ($pos === $start) {
                break;
            }
            $keys[] = substr($path, $start, $pos - $start);

            if ($pos >= $len) {
                break;
            }
            if ($path[$pos] === '.') {
                // Stop before recursive descent '..'
                if ($pos + 1 < $len && $path[$pos + 1] === '.') {
                    break;
                }
                $pos++;
                continue;
            }

            // Stop before '[', '*', '?', etc.
            break;
        }

        return $keys;
    }

    /**
     * Computes unsigned 64-bit FNV-1a hash of $bytes modulo $modulus using exact
     * 32-bit half-word arithmetic (no float overflow, no GMP/BCMath required).
     */
    public static function fnv1a64Mod(string $bytes, int $modulus): int
    {
        if ($modulus < 1) {
            throw new \InvalidArgumentException('Modulus must be >= 1');
        }

        $hi = self::FNV_OFFSET_HI;
        $lo = self::FNV_OFFSET_LO;
        $len = strlen($bytes);

        for ($i = 0; $i < $len; $i++) {
            $lo ^= ord($bytes[$i]);

            // Exact 64-bit multiply: (hi * 2^32 + lo) * (pHi * 2^32 + pLo) mod 2^64
            // Max intermediate values are < 3 * 10^12, well within signed 64-bit int.
            $loProd = $lo * self::FNV_PRIME_LO;
            $newLo = $loProd & 0xffffffff;
            $carry = ($loProd >> 32) & 0xffffffff;
            $hiProd = ($hi * self::FNV_PRIME_LO) + ($lo * self::FNV_PRIME_HI) + $carry;

            $hi = $hiProd & 0xffffffff;
            $lo = $newLo;
        }

        // Exact unsigned 64-bit modulo via 16-bit limbs (safe for modulus up to 2^46).
        $rem = $hi % $modulus;
        $rem = (($rem << 16) + (($lo >> 16) & 0xffff)) % $modulus;
        $rem = (($rem << 16) + ($lo & 0xffff)) % $modulus;

        return $rem;
    }

    /**
     * @param list<string> $leadingKeys
     */
    private function depthFor(array $leadingKeys): int
    {
        $leadingCount = count($leadingKeys);
        foreach ($this->rules as $rule) {
            $prefixKeys = $rule['keys'];
            $prefixLen = count($prefixKeys);
            if ($prefixLen > $leadingCount) {
                continue;
            }
            $matches = true;
            for ($i = 0; $i < $prefixLen; $i++) {
                if ($leadingKeys[$i] !== $prefixKeys[$i]) {
                    $matches = false;
                    break;
                }
            }
            if ($matches) {
                return $rule['depth'];
            }
        }

        return $this->defaultDepth;
    }

    private static function isKeyByte(string $ch): bool
    {
        $c = ord($ch);

        return ($c >= 0x41 && $c <= 0x5a) // A-Z
            || ($c >= 0x61 && $c <= 0x7a) // a-z
            || ($c >= 0x30 && $c <= 0x39) // 0-9
            || $c === 0x5f // _
            || $c === 0x2d; // -
    }
}
