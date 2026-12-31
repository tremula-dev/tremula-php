<?php

declare(strict_types=1);

namespace Tremula;

use Tremula\Exception\ProtocolException;

/**
 * What a single connection can do besides OperationsTrait: prepared paths and subscriptions.
 */
trait ConnectionOperationsTrait
{
    abstract public function subscribe(Request $request, int $bufferSize = 64, bool $forwarded = false): Subscription;

    /**
     * Prepares a path template on this connection and returns a reusable 6-byte "PH" handle.
     */
    public function preparePath(string|Bytes $path): Bytes
    {
        $res = $this->call('path.prepare', $path);
        if (!$res instanceof Bytes) {
            throw new ProtocolException('Expected Bytes handle from path.prepare');
        }

        return $res;
    }

    // --- Live Push Subscriptions ---

    public function watch(string $path = '.', int $bufferSize = 64): Subscription
    {
        return $this->subscribe(new Request('watch', $path), $bufferSize);
    }

    public function streamFollow(string $path, string $after = '$', int $bufferSize = 64): Subscription
    {
        return $this->subscribe(new Request('stream.follow', $path, null, ['after' => $after]), $bufferSize);
    }

    public function liveQuery(string $queryPath, int $bufferSize = 64): Subscription
    {
        return $this->subscribe(new Request('live_query', $queryPath), $bufferSize);
    }
}
