<?php

declare(strict_types=1);

namespace Tremula;

/**
 * Explicit binary byte-string wrapper so CBOR major type 2 byte strings are
 * cleanly distinguished from UTF-8 text strings (major type 3).
 */
final class Bytes implements \Stringable
{
    public function __construct(
        private readonly string $data,
    ) {
    }

    public static function fromHex(string $hex): self
    {
        $bin = hex2bin($hex);
        if ($bin === false) {
            throw new \InvalidArgumentException('Invalid hexadecimal string');
        }

        return new self($bin);
    }

    public function getData(): string
    {
        return $this->data;
    }

    public function toString(): string
    {
        return $this->data;
    }

    public function __toString(): string
    {
        return $this->data;
    }

    public function length(): int
    {
        return strlen($this->data);
    }

    public function toHex(): string
    {
        return bin2hex($this->data);
    }

    public function equals(self $other): bool
    {
        return $this->data === $other->data;
    }
}
