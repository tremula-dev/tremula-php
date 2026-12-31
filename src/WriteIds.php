<?php

declare(strict_types=1);

namespace Tremula;

/**
 * Tracks monotonic per-slot write IDs and the oldest unanswered write number.
 */
final class WriteIds
{
    private string $session;
    private int $number = 0;

    /** @var array<int, true> Insertion-ordered set of unanswered write numbers */
    private array $unanswered = [];

    public function __construct(?string $session = null)
    {
        $this->session = $session ?? bin2hex(random_bytes(8));
    }

    public function getSession(): string
    {
        return $this->session;
    }

    public function take(): WriteId
    {
        $number = ++$this->number;
        $this->unanswered[$number] = true;
        $oldest = array_key_first($this->unanswered);

        return new WriteId($this->session, $number, $oldest);
    }

    public function answered(WriteId $id): void
    {
        unset($this->unanswered[$id->number]);
    }

    public function unansweredCount(): int
    {
        return count($this->unanswered);
    }
}
