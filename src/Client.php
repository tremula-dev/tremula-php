<?php

declare(strict_types=1);

namespace Tremula;

use Tremula\Exception\NotSentException;
use Tremula\Exception\ProtocolException;
use Tremula\Exception\TremulaException;

/**
 * Native multiplexed binary CBOR client for Tremula.
 *
 * Supports TCP, TLS, and Unix domain sockets, out-of-order reply demultiplexing,
 * coalesced pipelines, fire-and-forget NO_REPLY requests, prepared path handles,
 * and interleaved live Push subscriptions on a single connection.
 */
class Client
{
    use OperationsTrait;

    public const VERSION = '0.1.0';
    public const DEFAULT_PORT = 7420;
    public const MAX_PIPELINE_BATCH = 16_384;
    private const WRITE_CHUNK_BYTES = 16_384;
    private const READ_CHUNK_BYTES = 65_536;

    /** @var resource|null */
    private $socket;
    private string $readBuf = '';
    private int $nextId = 1;
    private bool $closed = false;
    private ?string $closeReason = null;

    /** @var array<int, true> Request IDs currently awaiting a reply */
    private array $pendingIds = [];

    /** @var array<int, Frame> Replies received out-of-order and buffered by ID */
    private array $receivedReplies = [];

    /** @var array<int, Subscription> Active subscriptions keyed by frame ID */
    private array $subscriptions = [];

    /**
     * @param bool|array<string, mixed> $tls True for default TLS verification, or an array of PHP SSL stream context options
     */
    public function __construct(
        string $host = '127.0.0.1',
        int $port = self::DEFAULT_PORT,
        ?string $token = null,
        bool|array $tls = false,
        ?float $connectTimeout = null,
        ?string $tlsName = null,
        ?string $unixPath = null,
    ) {
        $timeout = $connectTimeout ?? (float) ini_get('default_socket_timeout');
        if ($timeout <= 0.0) {
            $timeout = 30.0;
        }

        if ($unixPath !== null) {
            $address = 'unix://' . $unixPath;
            $context = stream_context_create();
            $useTls = false;
        } elseif ($tls !== false) {
            $address = "tls://{$host}:{$port}";
            $sslOpts = [
                'peer_name' => $tlsName ?? $host,
                'verify_peer' => true,
                'verify_peer_name' => true,
            ];
            if (is_array($tls)) {
                $sslOpts = array_merge($sslOpts, $tls);
            }
            $context = stream_context_create(['ssl' => $sslOpts]);
            $useTls = true;
        } else {
            $address = "tcp://{$host}:{$port}";
            $context = stream_context_create();
            $useTls = false;
        }

        $errno = 0;
        $errstr = '';
        $stream = @stream_socket_client(
            $address,
            $errno,
            $errstr,
            $timeout,
            STREAM_CLIENT_CONNECT,
            $context,
        );

        if ($stream === false) {
            throw new TremulaException("Failed to connect to {$address}: [{$errno}] {$errstr}");
        }

        stream_set_blocking($stream, true);

        if (!$useTls && $unixPath === null && function_exists('socket_import_stream')) {
            $rawSock = @socket_import_stream($stream);
            if ($rawSock !== false) {
                @socket_set_option($rawSock, SOL_TCP, TCP_NODELAY, 1);
            }
        }

        $this->socket = $stream;

        if ($token !== null) {
            try {
                $this->auth($token);
            } catch (\Throwable $e) {
                $this->close();
                throw $e;
            }
        }
    }

    public static function unix(string $path, ?string $token = null, ?float $connectTimeout = null): self
    {
        return new self(token: $token, connectTimeout: $connectTimeout, unixPath: $path);
    }

    /**
     * Wraps an already-connected PHP stream resource (useful for custom transports or tests).
     *
     * @param resource $stream
     */
    public static function fromStream($stream, ?string $token = null): self
    {
        if (!is_resource($stream)) {
            throw new \InvalidArgumentException('Expected a valid stream resource');
        }

        $ref = new \ReflectionClass(self::class);
        /** @var self $client */
        $client = $ref->newInstanceWithoutConstructor();
        stream_set_blocking($stream, true);
        $client->socket = $stream;

        if ($token !== null) {
            try {
                $client->auth($token);
            } catch (\Throwable $e) {
                $client->close();
                throw $e;
            }
        }

        return $client;
    }

    public function __destruct()
    {
        $this->close();
    }

    public function close(): void
    {
        $this->shutDown('Client is closed');
    }

    public function isClosed(): bool
    {
        return $this->closed;
    }

    /**
     * Authenticates the connection with an ACL token.
     *
     * @return array<string, mixed>
     */
    public function auth(string $token): array
    {
        /** @var array<string, mixed> */
        return $this->call('auth', null, $token);
    }

    /**
     * Sends a request and awaits its matching Response (or throws ClientException on Error).
     *
     * @param array<string, mixed>|null $opts
     */
    public function call(
        string|Request $opOrRequest,
        string|Bytes|null $path = null,
        mixed $value = null,
        ?array $opts = null,
        bool $forwarded = false,
        ?float $timeout = null,
    ): mixed {
        $request = $opOrRequest instanceof Request
            ? $opOrRequest
            : new Request($opOrRequest, $path, $value, $opts);

        $flags = $forwarded ? Frame::FLAG_FORWARDED : Frame::FLAG_NONE;
        $id = $this->allocateIds(1);
        $this->pendingIds[$id] = true;

        try {
            $wire = Frame::request($request, $id, $flags)->encode();
            $this->writeAll($wire);
            $frame = $this->readReply($id, $timeout);
        } finally {
            unset($this->pendingIds[$id], $this->receivedReplies[$id]);
        }

        return $this->unwrapFrame($frame);
    }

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

    /**
     * Sends a request with NO_REPLY flag and id 0; the server does not send a reply.
     *
     * @param array<string, mixed>|null $opts
     */
    public function sendNoReply(
        string|Request $opOrRequest,
        string|Bytes|null $path = null,
        mixed $value = null,
        ?array $opts = null,
    ): void {
        if ($this->closed) {
            throw new NotSentException($this->closeReason ?? 'Connection closed');
        }

        $request = $opOrRequest instanceof Request
            ? $opOrRequest
            : new Request($opOrRequest, $path, $value, $opts);

        $wire = Frame::request($request, Frame::CONNECTION_ID, Frame::FLAG_NO_REPLY)->encode();
        $this->writeAll($wire);
    }

    /**
     * Sends requests pipelined with coalesced writes and returns decoded responses in order.
     *
     * @param list<Request> $requests
     * @return list<mixed>
     */
    public function pipeline(array $requests, ?float $timeout = null): array
    {
        $total = count($requests);
        if ($total === 0) {
            return [];
        }

        $results = [];
        $offset = 0;

        while ($offset < $total) {
            $count = min(self::MAX_PIPELINE_BATCH, $total - $offset);
            $baseId = $this->allocateIds($count);

            for ($i = 0; $i < $count; $i++) {
                $this->pendingIds[$baseId + $i] = true;
            }

            try {
                $buf = '';
                for ($i = 0; $i < $count; $i++) {
                    $buf .= Frame::request($requests[$offset + $i], $baseId + $i, Frame::FLAG_NONE)->encode();
                    if (strlen($buf) >= self::WRITE_CHUNK_BYTES) {
                        $this->writeAll($buf);
                        $buf = '';
                    }
                }
                if ($buf !== '') {
                    $this->writeAll($buf);
                }
            } catch (\Throwable $e) {
                for ($i = 0; $i < $count; $i++) {
                    unset($this->pendingIds[$baseId + $i], $this->receivedReplies[$baseId + $i]);
                }
                $this->shutDown('Pipeline was interrupted: ' . $e->getMessage());
                throw $e;
            }

            $deadline = $timeout !== null ? microtime(true) + $timeout : null;
            $batchFrames = [];
            $remaining = $count;

            try {
                for ($i = 0; $i < $count; $i++) {
                    $id = $baseId + $i;
                    if (isset($this->receivedReplies[$id])) {
                        $batchFrames[$id] = $this->receivedReplies[$id];
                        unset($this->receivedReplies[$id], $this->pendingIds[$id]);
                        $remaining--;
                    }
                }

                while ($remaining > 0) {
                    $remTimeout = null;
                    if ($deadline !== null) {
                        $remTimeout = $deadline - microtime(true);
                        if ($remTimeout <= 0.0) {
                            $this->shutDown("No pipeline reply within {$timeout} seconds");
                            throw new TremulaException($this->closeReason ?? 'Read timed out');
                        }
                    }

                    $frame = $this->readFrame($remTimeout);
                    if ($frame === null) {
                        $this->shutDown("No pipeline reply within {$timeout} seconds");
                        throw new TremulaException($this->closeReason ?? 'Read timed out');
                    }

                    $this->dispatchFrame($frame);

                    if ($frame->id >= $baseId && $frame->id < $baseId + $count && isset($this->receivedReplies[$frame->id])) {
                        $batchFrames[$frame->id] = $this->receivedReplies[$frame->id];
                        unset($this->receivedReplies[$frame->id], $this->pendingIds[$frame->id]);
                        $remaining--;
                    }
                }
            } finally {
                for ($i = 0; $i < $count; $i++) {
                    unset($this->pendingIds[$baseId + $i], $this->receivedReplies[$baseId + $i]);
                }
            }

            for ($i = 0; $i < $count; $i++) {
                $results[] = $this->unwrapFrame($batchFrames[$baseId + $i]);
            }

            $offset += $count;
        }

        return $results;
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

    public function subscribe(Request $request, int $bufferSize = 64, bool $forwarded = false): Subscription
    {
        $flags = $forwarded ? Frame::FLAG_FORWARDED : Frame::FLAG_NONE;
        $id = $this->allocateIds(1);
        $path = is_string($request->path) ? $request->path : '.';
        $sub = new Subscription($this, $id, $path, $bufferSize);

        $this->pendingIds[$id] = true;
        $this->subscriptions[$id] = $sub;

        try {
            $wire = Frame::request($request, $id, $flags)->encode();
            $this->writeAll($wire);
            $frame = $this->readReply($id, null);
            $sub->acknowledge($this->unwrapFrame($frame));
        } catch (\Throwable $e) {
            unset($this->pendingIds[$id], $this->receivedReplies[$id], $this->subscriptions[$id]);
            $sub->markClosed();
            throw $e;
        } finally {
            unset($this->pendingIds[$id], $this->receivedReplies[$id]);
        }

        return $sub;
    }

    /**
     * Unsubscribes an active subscription. Returns false if it had already ended.
     */
    public function unsubscribe(Subscription $sub): bool
    {
        $id = $sub->getId();
        if (($this->subscriptions[$id] ?? null) !== $sub) {
            return false;
        }

        $wasActive = (bool) $this->call('unsubscribe', null, $id);
        if (($this->subscriptions[$id] ?? null) === $sub) {
            unset($this->subscriptions[$id]);
        }
        $sub->markClosed();

        return $wasActive;
    }

    /**
     * Reads frames from the wire until $sub receives an event, closes, or times out.
     *
     * @internal
     */
    public function receiveForSubscription(Subscription $sub, ?float $timeoutSeconds = null): mixed
    {
        $deadline = $timeoutSeconds !== null ? microtime(true) + $timeoutSeconds : null;

        while (true) {
            if ($sub->hasBuffered()) {
                return $sub->shiftBuffered();
            }
            if ($sub->isClosed() || $this->closed) {
                return null;
            }

            $remaining = null;
            if ($deadline !== null) {
                $remaining = $deadline - microtime(true);
                if ($remaining <= 0.0) {
                    return null;
                }
            }

            try {
                $frame = $this->readFrame($remaining);
            } catch (TremulaException) {
                if ($sub->hasBuffered()) {
                    return $sub->shiftBuffered();
                }

                return null;
            }

            if ($frame === null) {
                return null;
            }

            $this->dispatchFrame($frame);
        }
    }

    // --- Wire Multiplexing Internals ---

    private function allocateIds(int $count): int
    {
        if ($this->closed) {
            throw new NotSentException($this->closeReason ?? 'Connection closed');
        }

        $base = $this->nextId;
        $wrapped = false;

        while (true) {
            if ($base + $count - 1 > 0xffff) {
                if ($wrapped) {
                    throw new TremulaException('No free request ids on this connection');
                }
                $wrapped = true;
                $base = 1;
            }

            $busy = $this->highestIdInUse($base, $count);
            if ($busy === null) {
                break;
            }
            $base = $busy + 1;
        }

        $this->nextId = $base + $count;
        if ($this->nextId > 0xffff) {
            $this->nextId = 1;
        }

        return $base;
    }

    private function highestIdInUse(int $base, int $count): ?int
    {
        $last = $base + $count - 1;
        $highest = null;

        if ($count === 1) {
            if (
                isset($this->pendingIds[$base])
                || isset($this->receivedReplies[$base])
                || isset($this->subscriptions[$base])
            ) {
                return $base;
            }

            return null;
        }

        foreach ([$this->pendingIds, $this->receivedReplies, $this->subscriptions] as $table) {
            foreach ($table as $used => $_) {
                if ($used >= $base && $used <= $last) {
                    $highest = $highest === null ? $used : max($highest, $used);
                }
            }
        }

        return $highest;
    }

    private function writeAll(string $data): void
    {
        if ($this->closed || $this->socket === null) {
            throw new NotSentException($this->closeReason ?? 'Connection closed');
        }

        $len = strlen($data);
        $written = 0;

        while ($written < $len) {
            $chunk = $written === 0 ? $data : substr($data, $written);
            $n = @fwrite($this->socket, $chunk);
            if ($n === false || $n === 0) {
                $this->shutDown('Socket write failed');
                throw new TremulaException('Socket write failed');
            }
            $written += $n;
        }

        @fflush($this->socket);
    }

    private function readReply(int $id, ?float $timeoutSeconds): Frame
    {
        $deadline = $timeoutSeconds !== null ? microtime(true) + $timeoutSeconds : null;

        while (true) {
            if (isset($this->receivedReplies[$id])) {
                $frame = $this->receivedReplies[$id];
                unset($this->receivedReplies[$id]);

                return $frame;
            }

            if ($this->closed) {
                throw new TremulaException($this->closeReason ?? 'Connection closed');
            }

            $remaining = null;
            if ($deadline !== null) {
                $remaining = $deadline - microtime(true);
                if ($remaining <= 0.0) {
                    $this->shutDown("No reply within {$timeoutSeconds} seconds");
                    throw new TremulaException($this->closeReason ?? 'Read timed out');
                }
            }

            $frame = $this->readFrame($remaining);
            if ($frame === null) {
                $this->shutDown("No reply within {$timeoutSeconds} seconds");
                throw new TremulaException($this->closeReason ?? 'Read timed out');
            }

            $this->dispatchFrame($frame);
        }
    }

    private function readFrame(?float $timeoutSeconds): ?Frame
    {
        $deadline = $timeoutSeconds !== null ? microtime(true) + $timeoutSeconds : null;

        if (!$this->fillBuffer(Frame::HEADER_SIZE, $deadline)) {
            return null;
        }

        $headerBytes = substr($this->readBuf, 0, Frame::HEADER_SIZE);
        try {
            $header = Frame::decodeHeader($headerBytes);
        } catch (ProtocolException $e) {
            $this->shutDown($e->getMessage());
            throw $e;
        }

        $totalLen = Frame::HEADER_SIZE + $header['payloadLen'];
        if (!$this->fillBuffer($totalLen, $deadline)) {
            return null;
        }

        $payload = $header['payloadLen'] === 0
            ? ''
            : substr($this->readBuf, Frame::HEADER_SIZE, $header['payloadLen']);
        $this->readBuf = strlen($this->readBuf) === $totalLen
            ? ''
            : substr($this->readBuf, $totalLen);

        return new Frame($header['type'], $header['id'], $payload, $header['flags']);
    }

    private function fillBuffer(int $needed, ?float $deadline): bool
    {
        while (strlen($this->readBuf) < $needed) {
            if ($this->closed || $this->socket === null) {
                throw new TremulaException($this->closeReason ?? 'Connection closed');
            }

            if ($deadline !== null) {
                $meta = stream_get_meta_data($this->socket);
                if (($meta['unread_bytes'] ?? 0) <= 0) {
                    $remaining = $deadline - microtime(true);
                    if ($remaining <= 0.0) {
                        return false;
                    }
                    $sec = (int) floor($remaining);
                    $usec = (int) (($remaining - $sec) * 1_000_000);
                    $read = [$this->socket];
                    $write = null;
                    $except = null;
                    $ready = @stream_select($read, $write, $except, $sec, $usec);
                    if ($ready === false) {
                        $this->shutDown('stream_select failed');
                        throw new TremulaException('stream_select failed');
                    }
                    if ($ready === 0) {
                        return false;
                    }
                }
            }

            $chunk = @fread($this->socket, self::READ_CHUNK_BYTES);
            if ($chunk === false || ($chunk === '' && feof($this->socket))) {
                $this->shutDown('Connection closed');
                throw new TremulaException('Connection closed');
            }
            if ($chunk === '') {
                if ($deadline !== null && microtime(true) >= $deadline) {
                    return false;
                }
                continue;
            }
            $this->readBuf .= $chunk;
        }

        return true;
    }

    private function dispatchFrame(Frame $frame): void
    {
        if ($frame->type === Frame::TYPE_RESPONSE || $frame->type === Frame::TYPE_ERROR) {
            if ($frame->id === Frame::CONNECTION_ID) {
                $err = $frame->decodeError();
                $this->shutDown('Server closed the connection: ' . $err->getMessage());
                throw $err;
            }
            if (isset($this->pendingIds[$frame->id])) {
                $this->receivedReplies[$frame->id] = $frame;
            }

            return;
        }

        if ($frame->type === Frame::TYPE_PUSH) {
            $sub = $this->subscriptions[$frame->id] ?? null;
            if ($sub === null) {
                return;
            }

            $event = $frame->decodeValue();
            $delivered = $sub->deliver($event);

            if ($frame->isEndOfStream()) {
                unset($this->subscriptions[$frame->id]);
                $sub->markClosed();
            } elseif (!$delivered) {
                unset($this->subscriptions[$frame->id]);
                // Best-effort NO_REPLY unsubscribe so server stops pushing for lagged sub.
                try {
                    $this->sendNoReply('unsubscribe', null, $frame->id);
                } catch (\Throwable) {
                }
            }

            return;
        }

        $this->shutDown('Unexpected Request frame from server');
        throw new ProtocolException('Unexpected Request frame from server');
    }

    private function unwrapFrame(Frame $frame): mixed
    {
        if ($frame->type === Frame::TYPE_ERROR) {
            throw $frame->decodeError();
        }

        return $frame->decodeValue();
    }

    private function shutDown(string $reason): void
    {
        if ($this->closed) {
            return;
        }
        $this->closed = true;
        $this->closeReason = $reason;
        $this->pendingIds = [];
        $this->receivedReplies = [];
        foreach ($this->subscriptions as $sub) {
            $sub->markClosed();
        }
        $this->subscriptions = [];
        if ($this->socket !== null && is_resource($this->socket)) {
            @fclose($this->socket);
        }
        $this->socket = null;
    }
}
