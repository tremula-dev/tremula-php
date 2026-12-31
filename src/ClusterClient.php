<?php

declare(strict_types=1);

namespace Tremula;

use Tremula\Exception\ClientException;
use Tremula\Exception\NotSentException;
use Tremula\Exception\ProtocolException;
use Tremula\Exception\TremulaException;

/**
 * Topology-aware Tremula cluster client.
 *
 * Automatically discovers cluster topology via `cluster.topology`, routes writes
 * to slot primaries and reads to primaries or in-sync replicas using FNV-1a 64-bit
 * slot routing, maintains 1500ms read-your-writes stickiness per slot, attaches
 * per-slot idempotent `write_id`s to mutating operations, and retries transparently
 * across `TRYAGAIN` and node/socket failures.
 */
class ClusterClient
{
    use OperationsTrait;

    public const READ_YOUR_WRITES_MS = 1500;
    public const READ_ATTEMPTS = 8;
    public const AVOID_MS = 1000;
    private const TOPOLOGY_TIMEOUT_S = 5.0;

    /** @var array<string, true> Mutating operations that require primary routing and write_id */
    private const WRITE_OPS = [
        'set' => true,
        'merge' => true,
        'del' => true,
        'incr' => true,
        'decr' => true,
        'incr_float' => true,
        'toggle' => true,
        'expire' => true,
        'persist' => true,
        'touch' => true,
        'batch' => true,
        'flush' => true,
        'lease.acquire' => true,
        'lease.renew' => true,
        'lease.release' => true,
        'list.push' => true,
        'list.pop' => true,
        'set.add' => true,
        'set.rem' => true,
        'stream.add' => true,
        'stream.trim' => true,
        'stream.group.create' => true,
        'stream.group.read' => true,
        'stream.group.ack' => true,
        'zset.add' => true,
        'zset.rem' => true,
        'zset.incr' => true,
        'zset.pop_min' => true,
        'zset.pop_max' => true,
        'bloom.add' => true,
        'hll.add' => true,
        'hll.merge' => true,
        'ts.add' => true,
        'bit.set' => true,
        'bit.op' => true,
        'call' => true,
    ];

    /** In a pipeline, none of these is repeated once it may have been sent, because that could undo a later one. */
    private const PLUGIN_CHANGES = [
        'plugin.attach' => true,
        'plugin.detach' => true,
        'plugin.prune' => true,
    ];

    /** @var list<array{host: string, port: int}> */
    private array $seeds = [];
    private ?string $token;
    /** @var bool|array<string, mixed> */
    private bool|array $tls;
    private ?float $writeTimeout;
    private ?float $connectTimeout;

    private int $epoch = 0;
    private ShardRouter $router;

    /** @var array<string, array{id: string, name: string, host: string, port: int, tls_name: ?string}> */
    private array $nodes = [];

    /** @var list<array{primary: ?string, copies: list<string>}> */
    private array $slots = [];

    /** @var array<int, float> Per-slot last-written monotonic timestamp in ms */
    private array $lastWritten = [];

    /** @var array<string, float> Node IDs temporarily avoided after transport failure */
    private array $failed = [];

    /** @var array<string, Client> Persistent peer connections keyed by node ID */
    private array $peers = [];

    private string $run;
    /** @var array<int, WriteIds> */
    private array $slotWriteIds = [];
    private WriteIds $nilWriteIds;
    private bool $closed = false;

    /**
     * @param list<array{0: string, 1: int}|string> $seeds List of [host, port] tuples or "host:port" strings
     * @param bool|array<string, mixed> $tls
     */
    public function __construct(
        array $seeds,
        ?string $token = null,
        bool|array $tls = false,
        ?float $writeTimeout = null,
        ?float $connectTimeout = null,
    ) {
        if ($seeds === []) {
            throw new \InvalidArgumentException('ClusterClient requires at least one seed address');
        }

        foreach ($seeds as $seed) {
            if (is_array($seed) && count($seed) === 2) {
                $this->seeds[] = ['host' => (string) $seed[0], 'port' => (int) $seed[1]];
            } elseif (is_string($seed)) {
                $pos = strrpos($seed, ':');
                if ($pos === false) {
                    $this->seeds[] = ['host' => $seed, 'port' => Client::DEFAULT_PORT];
                } else {
                    $this->seeds[] = [
                        'host' => substr($seed, 0, $pos),
                        'port' => (int) substr($seed, $pos + 1),
                    ];
                }
            } else {
                throw new \InvalidArgumentException('Each seed must be [host, port] or "host:port"');
            }
        }

        $this->token = $token;
        $this->tls = $tls;
        $this->writeTimeout = $writeTimeout;
        $this->connectTimeout = $connectTimeout;
        $this->router = new ShardRouter(1, 1);
        $this->run = bin2hex(random_bytes(8));
        $this->nilWriteIds = new WriteIds("{$this->run}.all");

        $this->refresh();
    }

    public function __destruct()
    {
        $this->close();
    }

    public function close(): void
    {
        $this->closed = true;
        foreach ($this->peers as $client) {
            $client->close();
        }
        $this->peers = [];
    }

    public function isClosed(): bool
    {
        return $this->closed;
    }

    /**
     * See Client::withIdentity().
     *
     * @param string|int|float|bool|array<mixed>|object $identity
     */
    public function withIdentity(string|int|float|bool|array|object $identity): IdentifiedClusterClient
    {
        return new IdentifiedClusterClient($this, new Identity($identity));
    }

    public function getEpoch(): int
    {
        return $this->epoch;
    }

    public function getRouter(): ShardRouter
    {
        return $this->router;
    }

    /**
     * @return list<array{id: string, name: string, host: string, port: int, tls_name: ?string}>
     */
    public function getNodes(): array
    {
        return array_values($this->nodes);
    }

    /**
     * Refreshes cached cluster topology from known nodes or seeds.
     */
    public function refresh(): void
    {
        $now = self::clockMs();
        $good = [];
        $bad = [];

        $knownNodes = array_values($this->nodes);
        shuffle($knownNodes);

        foreach ($knownNodes as $node) {
            if ($this->isAvoided($node['id'], $now)) {
                $bad[] = $node;
            } else {
                $good[] = $node;
            }
        }

        $candidates = array_merge($good, $bad);
        foreach ($this->seeds as $seed) {
            $candidates[] = [
                'id' => "seed {$seed['host']}:{$seed['port']}",
                'name' => $seed['host'],
                'host' => $seed['host'],
                'port' => $seed['port'],
                'tls_name' => null,
            ];
        }

        $lastError = null;
        foreach ($candidates as $node) {
            $isSeed = str_starts_with($node['id'], 'seed ');
            $client = null;
            try {
                $client = $this->peerFor($node);
                $topology = $client->call(
                    new Request('cluster.topology'),
                    timeout: self::TOPOLOGY_TIMEOUT_S,
                );
                if (is_array($topology)) {
                    $this->applyTopology($topology);

                    return;
                }
            } catch (\Throwable $e) {
                $this->evictPeer($node['id']);
                $lastError = $e;
            } finally {
                if ($isSeed && $client !== null) {
                    $client->close();
                }
            }
        }

        if ($lastError !== null) {
            throw $lastError;
        }

        throw new TremulaException('Unable to reach any cluster node');
    }

    /**
     * @param array<string, mixed>|null $opts
     */
    public function call(
        string|Request $opOrRequest,
        string|Bytes|null $path = null,
        mixed $value = null,
        ?array $opts = null,
    ): mixed {
        $request = Request::of($opOrRequest, $path, $value, $opts);

        if (self::isWrite($request)) {
            return $this->executeWrite($request);
        }

        $attempts = 0;
        $sentBefore = false;
        while (true) {
            $attempts++;
            $sent = false;
            try {
                $slot = $this->slotOf($request);
                $node = $this->selectTarget($request, $slot, false);

                return $this->sendTo($node, static function (Client $c) use ($request, &$sent): mixed {
                    $sent = true;

                    return $c->call($request);
                });
            } catch (TremulaException $e) {
                $sent = $sent && !$e instanceof NotSentException;
                $sentBefore = $sentBefore || $sent;
                if (!self::isTemporary($e) || $attempts >= self::READ_ATTEMPTS || $this->closed) {
                    throw self::honest($e, $sentBefore);
                }
                if (self::isRollBack($request) && $sent) {
                    throw $e;
                }
            }

            $this->tryElsewhere($attempts);
        }
    }

    /**
     * Routes and pipelines requests across one or more cluster nodes, preserving
     * per-slot ordering and returning results in the original request order.
     *
     * @param list<Request> $requests
     * @return list<mixed>
     */
    public function pipeline(array $requests): array
    {
        $count = count($requests);
        if ($count === 0) {
            return [];
        }

        $results = array_fill(0, $count, null);
        $slots = [];
        foreach ($requests as $i => $req) {
            $slots[$i] = $this->slotOf($req);
        }

        $taken = [];
        $identified = [];
        foreach ($requests as $i => $req) {
            if (!self::isWrite($req) || isset($req->opts['write_id'])) {
                $identified[$i] = $req;
            } else {
                $ids = $this->writeIdsFor($slots[$i]);
                $id = $ids->take();
                $taken[] = [$ids, $id];
                $identified[$i] = $id->attach($req);
            }
        }

        $remaining = range(0, $count - 1);

        try {
            $this->repeatUntilDone(function (bool &$anySent) use (&$remaining, &$results, $identified, $requests): void {
                $curSlots = [];
                foreach ($requests as $i => $req) {
                    $curSlots[$i] = $this->slotOf($req);
                }

                $groups = $this->groupByTarget($identified, $curSlots, $remaining);
                $failed = [];
                $temporary = null;
                $final = null;

                foreach ($groups as $nodeId => $indices) {
                    $node = $this->nodes[$nodeId] ?? null;
                    if ($node === null) {
                        $temporary = new TremulaException("Unknown cluster node: {$nodeId}");
                        $failed = array_merge($failed, $indices);
                        continue;
                    }

                    $batch = [];
                    foreach ($indices as $idx) {
                        $batch[] = $identified[$idx];
                    }

                    [$outcomes, $sent] = $this->runGroup($node, $batch);
                    foreach ($outcomes as $outcome) {
                        $anySent = $anySent || ($sent && !$outcome instanceof NotSentException);
                    }
                    $error = null;
                    $again = [];
                    foreach ($indices as $pos => $idx) {
                        $outcome = $outcomes[$pos];
                        $isError = $outcome instanceof \Throwable;
                        $isUnsent = $isError && (!$sent || $outcome instanceof NotSentException);
                        if (isset(self::PLUGIN_CHANGES[$identified[$idx]->op]) && !$isUnsent) {
                            // What happens to the others doesn't matter for this one.
                            $results[$idx] = $outcome;
                            continue;
                        }
                        $again[] = $idx;
                        if ($isError) {
                            $error ??= $outcome;
                        } else {
                            $results[$idx] = $outcome;
                        }
                    }
                    if ($error !== null && self::isTemporary($error)) {
                        $temporary = $error;
                        $failed = array_merge($failed, $again);
                    } elseif ($error !== null) {
                        $final = $error;
                    }
                }

                $now = self::clockMs();
                foreach ($remaining as $idx) {
                    if (self::isWrite($identified[$idx]) && $curSlots[$idx] !== null && !in_array($idx, $failed, true)) {
                        $this->lastWritten[$curSlots[$idx]] = $now;
                    }
                }

                if ($final !== null) {
                    throw $final;
                }

                sort($failed);
                $remaining = $failed;

                if ($temporary !== null) {
                    throw $temporary;
                }
            });
        } finally {
            foreach ($taken as [$ids, $id]) {
                $ids->answered($id);
            }
        }

        // Only requests that mustn't be repeated leave an error here.
        foreach ($results as $result) {
            if ($result instanceof \Throwable) {
                throw $result;
            }
        }

        return $results;
    }

    /**
     * @param array{id: string, name: string, host: string, port: int, tls_name: ?string} $node
     * @param list<Request> $requests
     * @return array{list<mixed>, bool} An outcome for each request, and whether they may have been sent
     */
    private function runGroup(array $node, array $requests): array
    {
        $sent = false;
        $outcomes = null;
        try {
            $this->sendTo($node, static function (Client $c) use ($requests, &$sent, &$outcomes): void {
                $sent = true;
                $outcomes = $c->pipelineOutcomes($requests);
                foreach ($outcomes as $outcome) {
                    // So that this node is avoided.
                    if ($outcome instanceof TremulaException && !$outcome instanceof ClientException && self::isTemporary($outcome)) {
                        throw $outcome;
                    }
                }
            });
        } catch (\Throwable $e) {
            $outcomes ??= array_fill(0, count($requests), $e);
        }

        return [$outcomes, $sent];
    }

    public static function isWrite(Request $request): bool
    {
        return isset(self::WRITE_OPS[$request->op]);
    }

    /**
     * Going back to the former version of a plugin exchanges the two, so doing it twice undoes it. It is only repeated
     * if it certainly wasn't sent: even after TRYAGAIN, it may have happened.
     */
    private static function isRollBack(Request $request): bool
    {
        return $request->op === 'plugin.attach' && (bool) ($request->opts['former'] ?? false);
    }

    /**
     * NotSentException promises that nothing has happened, which an earlier attempt or another request may belie.
     */
    private static function honest(\Throwable $e, bool $sent): \Throwable
    {
        return $sent && $e instanceof NotSentException ? new TremulaException($e->getMessage(), 0, $e) : $e;
    }

    private function executeWrite(Request $request): mixed
    {
        $slot = $this->slotOf($request);
        $ids = null;
        $writeId = null;

        if (!isset($request->opts['write_id'])) {
            $ids = $this->writeIdsFor($slot);
            $writeId = $ids->take();
            $identified = $writeId->attach($request);
        } else {
            $identified = $request;
        }

        try {
            $result = null;
            $this->repeatUntilDone(function (bool &$anySent) use ($request, $identified, &$result): void {
                $curSlot = $this->slotOf($request);
                $node = $this->selectTarget($request, $curSlot, true);
                $result = $this->sendTo($node, static function (Client $c) use ($identified, &$anySent): mixed {
                    try {
                        return $c->call($identified);
                    } catch (\Throwable $e) {
                        $anySent = $anySent || !$e instanceof NotSentException;
                        throw $e;
                    }
                });
                if ($curSlot !== null) {
                    $this->lastWritten[$curSlot] = self::clockMs();
                }
            });

            return $result;
        } finally {
            if ($ids !== null && $writeId !== null) {
                $ids->answered($writeId);
            }
        }
    }

    /**
     * @param \Closure(bool&): void $fn Sets its argument if something was sent
     */
    private function repeatUntilDone(\Closure $fn): void
    {
        $deadline = $this->writeTimeout !== null
            ? self::clockMs() + ($this->writeTimeout * 1000.0)
            : null;
        $attempts = 0;
        $anySent = false;

        while (true) {
            $attempts++;
            try {
                $fn($anySent);

                return;
            } catch (\Throwable $e) {
                if (
                    !self::isTemporary($e)
                    || $this->closed
                    || ($deadline !== null && self::clockMs() > $deadline)
                ) {
                    throw self::honest($e, $anySent);
                }
            }

            $this->tryElsewhere($attempts);
        }
    }

    private function tryElsewhere(int $attempts): void
    {
        if ($attempts > 1) {
            $maxMs = min(250, 5 << min($attempts, 6));
            $sleepMs = random_int(1, $maxMs);
            usleep($sleepMs * 1000);
        }
        try {
            $this->refresh();
        } catch (\Throwable) {
            // Will retry on next loop iteration.
        }
    }

    /**
     * @param list<Request> $requests
     * @param array<int, ?int> $slots
     * @param list<int> $indices
     * @return array<string, list<int>>
     */
    private function groupByTarget(array $requests, array $slots, array $indices): array
    {
        $writtenSlots = [];
        foreach ($indices as $i) {
            // Changes of plugins have no slot, but an order.
            if (self::isWrite($requests[$i]) || isset(self::PLUGIN_CHANGES[$requests[$i]->op])) {
                $slotKey = $slots[$i] === null ? 'null' : (string) $slots[$i];
                $writtenSlots[$slotKey] = true;
            }
        }

        $slotTargets = [];
        $groups = [];

        foreach ($indices as $i) {
            $slot = $slots[$i];
            $slotKey = $slot === null ? 'null' : (string) $slot;
            if (isset($writtenSlots[$slotKey])) {
                if (!isset($slotTargets[$slotKey])) {
                    $slotTargets[$slotKey] = $this->selectTarget($requests[$i], $slot, true);
                }
                $node = $slotTargets[$slotKey];
            } else {
                $node = $this->selectTarget($requests[$i], $slot, false);
            }
            $groups[$node['id']][] = $i;
        }

        return $groups;
    }

    /**
     * @param array{id: string, name: string, host: string, port: int, tls_name: ?string} $node
     */
    private function sendTo(array $node, callable $fn): mixed
    {
        try {
            $client = $this->peerFor($node);

            return $fn($client);
        } catch (ClientException|ProtocolException $e) {
            throw $e;
        } catch (TremulaException $e) {
            $this->recordFailure($node['id']);
            $this->evictPeer($node['id']);
            throw $e;
        }
    }

    /**
     * @param array{id: string, name: string, host: string, port: int, tls_name: ?string} $node
     */
    private function peerFor(array $node): Client
    {
        if ($this->closed) {
            throw new NotSentException('Client is closed');
        }

        $id = $node['id'];
        if (isset($this->peers[$id]) && !$this->peers[$id]->isClosed()) {
            return $this->peers[$id];
        }

        $client = new Client(
            host: $node['host'],
            port: $node['port'],
            token: $this->token,
            tls: $this->tls,
            connectTimeout: $this->connectTimeout,
            tlsName: $node['tls_name'],
        );

        // By a signal handler, for example.
        if ($this->closed) {
            $client->close();
            throw new NotSentException('Client is closed');
        }

        // Do not cache temporary seed connections under synthetic seed IDs.
        if (!str_starts_with($id, 'seed ')) {
            $this->peers[$id] = $client;
        }

        return $client;
    }

    private function evictPeer(string $nodeId): void
    {
        if (isset($this->peers[$nodeId])) {
            $this->peers[$nodeId]->close();
            unset($this->peers[$nodeId]);
        }
    }

    private function recordFailure(string $nodeId): void
    {
        $this->failed[$nodeId] = self::clockMs();
    }

    private function isAvoided(string $nodeId, float $now): bool
    {
        if (!isset($this->failed[$nodeId])) {
            return false;
        }

        return ($now - $this->failed[$nodeId]) < self::AVOID_MS;
    }

    private function writeIdsFor(?int $slot): WriteIds
    {
        if ($slot === null) {
            return $this->nilWriteIds;
        }
        if (!isset($this->slotWriteIds[$slot])) {
            $this->slotWriteIds[$slot] = new WriteIds("{$this->run}.{$slot}");
        }

        return $this->slotWriteIds[$slot];
    }

    private function slotOf(Request $request): ?int
    {
        if (is_string($request->path) && $request->op !== 'batch') {
            return $this->router->route($request->path);
        }

        foreach (self::extractRequestPaths($request) as $p) {
            return $this->router->route($p);
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private static function extractRequestPaths(Request $request): array
    {
        $paths = [];
        if (is_string($request->path)) {
            $paths[] = $request->path;
        }
        if (is_array($request->opts['sources'] ?? null)) {
            foreach ($request->opts['sources'] as $src) {
                if (is_string($src)) {
                    $paths[] = $src;
                }
            }
        }
        if ($request->op === 'batch') {
            if (is_array($request->opts['guards'] ?? null)) {
                foreach ($request->opts['guards'] as $guard) {
                    if (is_array($guard) && is_string($guard['path'] ?? null)) {
                        $paths[] = $guard['path'];
                    }
                }
            }
            if (is_array($request->value)) {
                foreach ($request->value as $nested) {
                    if ($nested instanceof Request) {
                        foreach (self::extractRequestPaths($nested) as $p) {
                            $paths[] = $p;
                        }
                    } elseif (is_array($nested)) {
                        if (is_string($nested[1] ?? null)) {
                            $paths[] = $nested[1];
                        }
                        if (is_array($nested[3]['sources'] ?? null)) {
                            foreach ($nested[3]['sources'] as $src) {
                                if (is_string($src)) {
                                    $paths[] = $src;
                                }
                            }
                        }
                    }
                }
            }
        }

        return $paths;
    }

    /**
     * @return array{id: string, name: string, host: string, port: int, tls_name: ?string}
     */
    private function selectTarget(Request $request, ?int $slot, bool $writes): array
    {
        if ($this->nodes === []) {
            throw new TremulaException('No active cluster nodes available');
        }

        $primaryOnly = $writes || (($request->opts['consistency'] ?? null) === 'primary');
        $now = self::clockMs();

        if ($slot !== null && isset($this->slots[$slot])) {
            $placement = $this->slots[$slot];
            if (isset($this->lastWritten[$slot]) && ($now - $this->lastWritten[$slot]) < self::READ_YOUR_WRITES_MS) {
                $primaryOnly = true;
            }

            $nodeId = null;
            if ($primaryOnly) {
                $nodeId = $placement['primary'];
            } elseif ($placement['copies'] !== []) {
                $copies = $placement['copies'];
                $nodeId = $copies[random_int(0, count($copies) - 1)];
            }

            if ($nodeId !== null && isset($this->nodes[$nodeId]) && !$this->isAvoided($nodeId, $now)) {
                return $this->nodes[$nodeId];
            }
        }

        $all = array_values($this->nodes);
        $good = [];
        foreach ($all as $node) {
            if (!$this->isAvoided($node['id'], $now)) {
                $good[] = $node;
            }
        }

        $pool = $good !== [] ? $good : $all;

        return $pool[random_int(0, count($pool) - 1)];
    }

    /**
     * @param array<string, mixed> $topology
     */
    private function applyTopology(array $topology): void
    {
        $epoch = (int) ($topology['epoch'] ?? 0);
        if ($epoch < $this->epoch) {
            return;
        }

        $slotCount = (int) ($topology['slot_count'] ?? ShardRouter::DEFAULT_SLOTS);
        $defaultDepth = (int) ($topology['default_depth'] ?? 1);
        $rules = [];
        if (is_array($topology['rules'] ?? null)) {
            foreach ($topology['rules'] as $prefix => $depth) {
                $rules[(string) $prefix] = (int) $depth;
            }
        }

        $nodes = [];
        if (is_array($topology['nodes'] ?? null)) {
            foreach ($topology['nodes'] as $id => $raw) {
                if (!is_array($raw)) {
                    continue;
                }
                if (($raw['suspended'] ?? false) === true) {
                    continue;
                }
                $nodes[(string) $id] = [
                    'id' => (string) $id,
                    'name' => (string) ($raw['name'] ?? $id),
                    'host' => (string) ($raw['host'] ?? '127.0.0.1'),
                    'port' => (int) ($raw['port'] ?? Client::DEFAULT_PORT),
                    'tls_name' => is_string($raw['tls_name'] ?? null) ? $raw['tls_name'] : null,
                ];
            }
        }

        if ($nodes === []) {
            return;
        }

        $slots = [];
        if (is_array($topology['slots'] ?? null)) {
            foreach ($topology['slots'] as $rawSlot) {
                if (!is_array($rawSlot)) {
                    continue;
                }
                $primary = is_string($rawSlot['primary'] ?? null) ? $rawSlot['primary'] : null;
                $copies = [];
                if (is_array($rawSlot['in_sync'] ?? null)) {
                    foreach ($rawSlot['in_sync'] as $replicaId) {
                        if (is_string($replicaId) && isset($nodes[$replicaId])) {
                            $copies[] = $replicaId;
                        }
                    }
                }
                if ($primary !== null && isset($nodes[$primary]) && !in_array($primary, $copies, true)) {
                    $copies[] = $primary;
                }
                $slots[] = ['primary' => $primary, 'copies' => $copies];
            }
        }

        if (count($this->slots) !== count($slots)) {
            $this->lastWritten = [];
        }

        $this->epoch = $epoch;
        $this->router = new ShardRouter($slotCount, $defaultDepth, $rules);
        $this->nodes = $nodes;
        $this->slots = $slots;

        foreach (array_keys($this->failed) as $nodeId) {
            if (!isset($nodes[$nodeId])) {
                unset($this->failed[$nodeId]);
            }
        }

        foreach (array_keys($this->peers) as $nodeId) {
            if (!isset($nodes[$nodeId])) {
                $this->evictPeer($nodeId);
            }
        }
    }

    private static function isTemporary(\Throwable $e): bool
    {
        if ($e instanceof ClientException) {
            return $e->getErrorCode() === 'TRYAGAIN';
        }
        if ($e instanceof ProtocolException) {
            return false;
        }

        return $e instanceof TremulaException;
    }

    private static function clockMs(): float
    {
        return hrtime(true) / 1_000_000.0;
    }
}
