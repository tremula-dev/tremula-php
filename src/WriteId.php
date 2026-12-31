<?php

declare(strict_types=1);

namespace Tremula;

/**
 * Identifies a single idempotent write: [session, number, oldest].
 */
final class WriteId
{
    public function __construct(
        public readonly string $session,
        public readonly int $number,
        public readonly int $oldest,
    ) {
    }

    /**
     * @return array{0: string, 1: int, 2: int}
     */
    public function toArray(): array
    {
        return [$this->session, $this->number, $this->oldest];
    }

    public function attach(Request $request): Request
    {
        return $request->withMergedOpts(['write_id' => $this->toArray()]);
    }
}
