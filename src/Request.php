<?php

declare(strict_types=1);

namespace Tremula;

/**
 * A command request encoded on the wire as the CBOR array [op, path?, value?, opts?]
 * with trailing nulls omitted.
 */
final class Request
{
    /** @var array<string, mixed>|null */
    public readonly ?array $opts;

    /**
     * @param array<string, mixed>|null $opts
     */
    public function __construct(
        public readonly string $op,
        public readonly string|Bytes|null $path = null,
        public readonly mixed $value = null,
        ?array $opts = null,
    ) {
        $this->opts = ($opts === null || $opts === []) ? null : $opts;
    }

    /**
     * Takes what call() does: a request, or the parts of one.
     *
     * @internal
     * @param array<string, mixed>|null $opts
     */
    public static function of(
        string|self $opOrRequest,
        string|Bytes|null $path = null,
        mixed $value = null,
        ?array $opts = null,
    ): self {
        return $opOrRequest instanceof self ? $opOrRequest : new self($opOrRequest, $path, $value, $opts);
    }

    /**
     * Number of array elements left once trailing nulls are omitted.
     */
    public function arity(): int
    {
        if ($this->opts !== null) {
            return 4;
        }
        if ($this->value !== null) {
            return 3;
        }
        if ($this->path !== null) {
            return 2;
        }

        return 1;
    }

    /**
     * Returns the request envelope as a plain PHP array [op, path?, value?, opts?]
     * suitable for nesting inside a batch request.
     *
     * @return list<mixed>
     */
    public function toArray(): array
    {
        return match ($this->arity()) {
            1 => [$this->op],
            2 => [$this->op, $this->path],
            3 => [$this->op, $this->path, $this->value],
            default => [$this->op, $this->path, $this->value, $this->opts],
        };
    }

    public function encode(): string
    {
        return Cbor::encodeRequest($this);
    }

    /**
     * @param array<string, mixed> $extraOpts
     */
    public function withMergedOpts(array $extraOpts): self
    {
        $merged = $this->opts ?? [];
        foreach ($extraOpts as $k => $v) {
            $merged[$k] = $v;
        }

        return new self($this->op, $this->path, $this->value, $merged);
    }
}
