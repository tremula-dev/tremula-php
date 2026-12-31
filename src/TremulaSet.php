<?php

declare(strict_types=1);

namespace Tremula;

/**
 * Explicit wrapper for CBOR Tag 258 (mathematical finite set).
 *
 * @implements \IteratorAggregate<int, mixed>
 */
final class TremulaSet implements \Countable, \IteratorAggregate
{
    /** @var list<mixed> */
    private array $items = [];

    /**
     * @param iterable<mixed> $items
     */
    public function __construct(iterable $items = [])
    {
        foreach ($items as $item) {
            if (!$this->contains($item)) {
                $this->items[] = $item;
            }
        }
    }

    /**
     * @return list<mixed>
     */
    public function toArray(): array
    {
        return $this->items;
    }

    public function count(): int
    {
        return count($this->items);
    }

    public function isEmpty(): bool
    {
        return $this->items === [];
    }

    public function contains(mixed $needle): bool
    {
        foreach ($this->items as $item) {
            if (self::valuesEqual($item, $needle)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return \ArrayIterator<int, mixed>
     */
    public function getIterator(): \ArrayIterator
    {
        return new \ArrayIterator($this->items);
    }

    private static function valuesEqual(mixed $a, mixed $b): bool
    {
        if ($a === $b) {
            return true;
        }
        if ($a instanceof Bytes && $b instanceof Bytes) {
            return $a->equals($b);
        }
        if ($a instanceof \DateTimeInterface && $b instanceof \DateTimeInterface) {
            return $a->format('U.u') === $b->format('U.u');
        }
        if ($a instanceof self && $b instanceof self) {
            if ($a->count() !== $b->count()) {
                return false;
            }
            foreach ($a->items as $item) {
                if (!$b->contains($item)) {
                    return false;
                }
            }

            return true;
        }

        return false;
    }
}
