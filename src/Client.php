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
    use ConnectionOperationsTrait;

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

    /** @var array<int, int> Subscriptions that lag and are being ended, keyed by the ID of the request for that */
    private array $ending = [];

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
     * This client on behalf of somebody who uses the application, such as ['user' => 17]. What that means is up to
     * the gates (see guides/GATES.md of the server). It uses the same connection.
     *
     * It can't be null: a request without an identity is from the application itself, which may do everything that
     * its token allows.
     *
     * @param string|int|float|bool|array<mixed>|object $identity Objects are mapped as by setObject()
     */
    public function withIdentity(string|int|float|bool|array|object $identity): IdentifiedClient
    {
        return new IdentifiedClient($this, new Identity($identity));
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
        $request = Request::of($opOrRequest, $path, $value, $opts);

        $flags = $forwarded ? Frame::FLAG_FORWARDED : Frame::FLAG_NONE;
        $id = $this->allocateIds(1);
        $this->pendingIds[$id] = true;

        try {
            $wire = Frame::request($request, $id, $flags)->encode();
            $frame = $this->exchange($wire, $id, $timeout);
        } finally {
            unset($this->pendingIds[$id], $this->receivedReplies[$id]);
        }

        return $this->unwrapFrame($frame);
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

        $request = Request::of($opOrRequest, $path, $value, $opts);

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
        $outcomes = $this->pipelineOutcomes($requests, $timeout);
        foreach ($outcomes as $i => $outcome) {
            if ($outcome instanceof NotSentException && $i > 0) {
                // Those before it were sent.
                throw new TremulaException($outcome->getMessage(), 0, $outcome);
            }
            if ($outcome instanceof \Throwable) {
                throw $outcome;
            }
        }

        return $outcomes;
    }

    /**
     * Like pipeline(), but returns what has become of each request: its result, or an exception. Those that certainly
     * weren't sent have a NotSentException.
     *
     * @internal
     * @param list<Request> $requests
     * @return list<mixed>
     */
    public function pipelineOutcomes(array $requests, ?float $timeout = null): array
    {
        $outcomes = [];
        $failed = false;
        foreach (array_chunk($requests, self::MAX_PIPELINE_BATCH) as $chunk) {
            $results = $failed
                ? array_fill(0, count($chunk), new NotSentException('An earlier request of the pipeline failed'))
                : $this->pipelineChunk($chunk, $timeout);
            foreach ($results as $result) {
                $failed = $failed || $result instanceof \Throwable;
                $outcomes[] = $result;
            }
        }

        return $outcomes;
    }

    /**
     * @param non-empty-list<Request> $requests
     * @return list<mixed> An outcome for each request
     */
    private function pipelineChunk(array $requests, ?float $timeout): array
    {
        $count = count($requests);
        try {
            $baseId = $this->allocateIds($count);
        } catch (TremulaException $e) {
            return array_fill(0, $count, $e);
        }
        for ($i = 0; $i < $count; $i++) {
            $this->pendingIds[$baseId + $i] = true;
        }

        $frames = [];
        $error = null;
        $written = false;
        try {
            $buf = '';
            foreach ($requests as $i => $request) {
                $buf .= Frame::request($request, $baseId + $i, Frame::FLAG_NONE)->encode();
                if (strlen($buf) >= self::WRITE_CHUNK_BYTES) {
                    $this->writeAll($buf);
                    $written = true;
                    $buf = '';
                }
            }
            if ($buf !== '') {
                $this->writeAll($buf);
            }

            $deadline = $timeout !== null ? microtime(true) + $timeout : null;
            while (count($frames) < $count) {
                $remaining = $deadline !== null ? $deadline - microtime(true) : null;
                $frame = $remaining === null || $remaining > 0.0 ? $this->readFrame($remaining) : null;
                if ($frame === null) {
                    throw new TremulaException("No pipeline reply within {$timeout} seconds");
                }
                $this->dispatchFrame($frame);
                if (isset($this->receivedReplies[$frame->id]) && $frame->id >= $baseId && $frame->id < $baseId + $count) {
                    $frames[$frame->id - $baseId] = $this->receivedReplies[$frame->id];
                    unset($this->receivedReplies[$frame->id], $this->pendingIds[$frame->id]);
                }
            }
        } catch (\Throwable $e) {
            // Nobody would read the other replies.
            $this->shutDown('Pipeline was interrupted: ' . $e->getMessage());
            // A signal handler can have closed the client in between.
            $error = $written && $e instanceof NotSentException ? new TremulaException($e->getMessage(), 0, $e) : $e;
        }

        $outcomes = [];
        for ($i = 0; $i < $count; $i++) {
            unset($this->pendingIds[$baseId + $i], $this->receivedReplies[$baseId + $i]);
            try {
                // Some may have been answered before the connection was lost.
                $outcomes[] = isset($frames[$i]) ? $this->unwrapFrame($frames[$i]) : $error;
            } catch (TremulaException $e) {
                $outcomes[] = $e;
            }
        }

        return $outcomes;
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
            $frame = $this->exchange($wire, $id, null);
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
        if (($this->subscriptions[$id] ?? null) !== $sub || $sub->isLagged()) {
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
                if ($frame === null) {
                    return null;
                }
                $this->dispatchFrame($frame);
            } catch (TremulaException) {
                if ($sub->hasBuffered()) {
                    return $sub->shiftBuffered();
                }

                return null;
            } catch (\Throwable $e) {
                $this->shutDown('Reading was interrupted: ' . $e->getMessage());
                throw $e;
            }
        }
    }

    // --- Wire Multiplexing Internals ---

    /**
     * Sends a request and waits for the reply. If something interrupts that, such as an exception of a signal handler,
     * this closes the connection: a part of a frame may have been written, or lost after it was read, and another
     * request could get the late reply.
     */
    private function exchange(string $wire, int $id, ?float $timeout): Frame
    {
        try {
            $this->writeAll($wire);

            return $this->readReply($id, $timeout);
        } catch (\Throwable $e) {
            $this->shutDown('A request was interrupted: ' . $e->getMessage());
            throw $e;
        }
    }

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
                || isset($this->ending[$base])
            ) {
                return $base;
            }

            return null;
        }

        foreach ([$this->pendingIds, $this->receivedReplies, $this->subscriptions, $this->ending] as $table) {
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

        try {
            while ($written < $len) {
                $chunk = $written === 0 ? $data : substr($data, $written);
                $n = @fwrite($this->socket, $chunk);
                if ($n === false || $n === 0 || $this->socket === null) {
                    $this->shutDown('Socket write failed');
                    throw new TremulaException($this->closeReason ?? 'Socket write failed');
                }
                $written += $n;
            }

            @fflush($this->socket);
        } catch (\Throwable $e) {
            // The server would take the next request for the rest of this one.
            $this->shutDown('Writing was interrupted: ' . $e->getMessage());
            throw $e;
        }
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
            if ($this->socket === null) {
                // A signal handler has closed the client.
                throw new TremulaException($this->closeReason ?? 'Connection closed');
            }
            // After default_socket_timeout, which isn't about how long a reply or an event may take.
            if (($chunk === false || $chunk === '') && stream_get_meta_data($this->socket)['timed_out']) {
                if ($deadline !== null && microtime(true) >= $deadline) {
                    return false;
                }
                continue;
            }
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
            if (isset($this->ending[$frame->id])) {
                unset($this->subscriptions[$this->ending[$frame->id]], $this->ending[$frame->id]);

                return;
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
                // The server may have sent more events, so its id stays taken until that has ended.
                try {
                    $id = $this->allocateIds(1);
                    $this->ending[$id] = $frame->id;
                    $this->writeAll(Frame::request(new Request('unsubscribe', null, $frame->id), $id)->encode());
                } catch (TremulaException) {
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
        $this->ending = [];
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
