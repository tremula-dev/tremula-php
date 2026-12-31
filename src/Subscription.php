<?php

declare(strict_types=1);

namespace Tremula;

/**
 * A live push subscription opened by Client::watch(), Client::streamFollow(),
 * or Client::liveQuery().
 */
final class Subscription
{
    /** @var \SplQueue<mixed> */
    private \SplQueue $buffer;
    private mixed $ack = null;
    private bool $closed = false;
    private bool $lagged = false;

    public function __construct(
        private readonly Client $client,
        private readonly int $id,
        private readonly string $path,
        private readonly int $bufferSize = 64,
    ) {
        $this->buffer = new \SplQueue();
    }

    public function getId(): int
    {
        return $this->id;
    }

    public function getPath(): string
    {
        return $this->path;
    }

    public function getAck(): mixed
    {
        return $this->ack;
    }

    public function isClosed(): bool
    {
        return $this->closed;
    }

    public function isLagged(): bool
    {
        return $this->lagged;
    }

    /**
     * Receives the next push event, returning buffered events first and then
     * reading live Push frames from the connection.
     *
     * Returns null if the timeout elapses or once the subscription is closed and drained.
     */
    public function receive(?float $timeoutSeconds = null): mixed
    {
        if (!$this->buffer->isEmpty()) {
            return $this->buffer->dequeue();
        }
        if ($this->closed) {
            return null;
        }

        return $this->client->receiveForSubscription($this, $timeoutSeconds);
    }

    /** @internal */
    public function acknowledge(mixed $ack): void
    {
        $this->ack = $ack;
    }

    /** @internal */
    public function hasBuffered(): bool
    {
        return !$this->buffer->isEmpty();
    }

    /** @internal */
    public function shiftBuffered(): mixed
    {
        return $this->buffer->dequeue();
    }

    /**
     * Buffers an incoming push event. Returns false if the buffer overflowed,
     * marking the subscription lagged and closed.
     *
     * @internal
     */
    public function deliver(mixed $event): bool
    {
        if ($this->closed) {
            return true;
        }
        if ($this->buffer->count() >= $this->bufferSize) {
            $this->lagged = true;
            $this->closed = true;

            return false;
        }
        $this->buffer->enqueue($event);

        return true;
    }

    /** @internal */
    public function markClosed(): void
    {
        $this->closed = true;
    }
}
