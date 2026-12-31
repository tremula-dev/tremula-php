<?php

declare(strict_types=1);

namespace Tremula;

use Tremula\Exception\TremulaException;

/**
 * Shared convenience operation surface implemented by both Client and ClusterClient.
 */
trait OperationsTrait
{
    /**
     * @param array<string, mixed>|null $opts
     */
    abstract public function call(
        string|Request $opOrRequest,
        string|Bytes|null $path = null,
        mixed $value = null,
        ?array $opts = null,
    ): mixed;

    // --- Connection & Admin ---

    public function ping(?string $msg = null): mixed
    {
        return $this->call('ping', null, $msg);
    }

    /**
     * @return array<string, mixed>
     */
    public function hello(?string $token = null): array
    {
        /** @var array<string, mixed> */
        return $this->call('hello', null, null, $token !== null ? ['token' => $token] : null);
    }

    /**
     * @return array<string, mixed>
     */
    public function info(): array
    {
        /** @var array<string, mixed> */
        return $this->call('info');
    }

    /**
     * @return array<string, mixed>
     */
    public function metrics(): array
    {
        /** @var array<string, mixed> */
        return $this->call('metrics');
    }

    public function dbsize(): int
    {
        return (int) $this->call('dbsize');
    }

    public function flush(?string $consistency = null): bool
    {
        return (bool) $this->call('flush', null, null, self::buildOpts(consistency: $consistency));
    }

    public function save(bool $all = false): int
    {
        return (int) $this->call('save', null, null, $all ? ['all' => true] : null);
    }

    /**
     * Returns null if there is nothing at $path.
     */
    public function memoryUsage(string $path): ?int
    {
        $res = $this->call('memory.usage', $path);

        return $res === null ? null : (int) $res;
    }

    /**
     * @return array<string, mixed>
     */
    public function memoryStats(): array
    {
        /** @var array<string, mixed> */
        return $this->call('memory.stats');
    }

    /**
     * @return list<mixed>
     */
    public function memoryTop(int $limit = 10): array
    {
        /** @var list<mixed> */
        return $this->call('memory.top', null, null, ['limit' => $limit]);
    }

    public function shardSetDepth(string $prefix, int $depth): bool
    {
        return (bool) $this->call('shard.set_depth', $prefix, $depth);
    }

    public function shardDelDepth(string $prefix): bool
    {
        return (bool) $this->call('shard.del_depth', $prefix);
    }

    /**
     * @return array<string, mixed>
     */
    public function shardRules(): array
    {
        /** @var array<string, mixed> */
        return $this->call('shard.rules');
    }

    /**
     * @return array<string, mixed>
     */
    public function shardRoute(string $path): array
    {
        /** @var array<string, mixed> */
        return $this->call('shard.route', $path);
    }

    /**
     * @return array<string, mixed>
     */
    public function shardStats(): array
    {
        /** @var array<string, mixed> */
        return $this->call('shard.stats');
    }

    /**
     * @return array<string, mixed>
     */
    public function clusterTopology(): array
    {
        /** @var array<string, mixed> */
        return $this->call('cluster.topology');
    }

    /**
     * @return array<string, mixed>
     */
    public function clusterDrain(?string $node = null): array
    {
        /** @var array<string, mixed> */
        return $this->call('cluster.drain', null, $node);
    }

    /**
     * @return array<string, mixed>
     */
    public function clusterUpgrade(): array
    {
        /** @var array<string, mixed> */
        return $this->call('cluster.upgrade');
    }

    // --- Tree ---

    /**
     * @param list<mixed>|null $params
     */
    public function get(string|Bytes $path, ?string $consistency = null, ?array $params = null): mixed
    {
        return $this->call('get', $path, null, self::buildOpts(consistency: $consistency, params: $params));
    }

    /**
     * Fetches the value at $path and hydrates it into an instance of $className,
     * returning null if the key does not exist or its value is null.
     *
     * @template T of object
     * @param class-string<T> $className
     * @param list<mixed>|null $params
     * @return T|null
     */
    public function getAs(
        string|Bytes $path,
        string $className,
        ?string $consistency = null,
        ?array $params = null,
    ): ?object {
        $raw = $this->get($path, $consistency, $params);
        if ($raw === null) {
            return null;
        }

        return TremulaMapper::fromValue($raw, $className);
    }

    /**
     * Like getAs(), but throws if the key does not exist or its value is null.
     *
     * @template T of object
     * @param class-string<T> $className
     * @param list<mixed>|null $params
     * @return T
     */
    public function getAsOrFail(
        string|Bytes $path,
        string $className,
        ?string $consistency = null,
        ?array $params = null,
    ): object {
        $object = $this->getAs($path, $className, $consistency, $params);
        if ($object === null) {
            throw new TremulaException($path instanceof Bytes ? 'Path not found' : "Path not found: \"{$path}\"");
        }

        return $object;
    }

    /**
     * @param list<mixed>|null $params
     * @return array<string, mixed>|null
     */
    public function getMeta(string|Bytes $path, ?string $consistency = null, ?array $params = null): ?array
    {
        $res = $this->call('get_meta', $path, null, self::buildOpts(consistency: $consistency, params: $params));

        return is_array($res) ? $res : null;
    }

    /**
     * @param list<mixed>|null $params
     */
    public function set(
        string|Bytes $path,
        mixed $value,
        ?int $ttlMs = null,
        ?int $ttlS = null,
        ?int $idleTtlMs = null,
        ?\DateTimeInterface $expiresAt = null,
        bool $nx = false,
        bool $xx = false,
        bool $keepTtl = false,
        ?int $ifVersion = null,
        ?string $consistency = null,
        ?array $params = null,
    ): bool {
        $opts = self::buildOpts(
            ttlMs: $ttlMs,
            ttlS: $ttlS,
            idleTtlMs: $idleTtlMs,
            expiresAt: $expiresAt,
            nx: $nx,
            xx: $xx,
            keepTtl: $keepTtl,
            ifVersion: $ifVersion,
            consistency: $consistency,
            params: $params,
        );

        return (bool) $this->call('set', $path, $value, $opts);
    }

    /**
     * Serializes $object via TremulaMapper::toValue() and stores it at $path.
     *
     * @param list<mixed>|null $params
     */
    public function setObject(
        string|Bytes $path,
        object $object,
        ?int $ttlMs = null,
        ?int $ttlS = null,
        ?int $idleTtlMs = null,
        ?\DateTimeInterface $expiresAt = null,
        bool $nx = false,
        bool $xx = false,
        bool $keepTtl = false,
        ?int $ifVersion = null,
        ?string $consistency = null,
        ?array $params = null,
    ): bool {
        $mapped = TremulaMapper::toValue($object);
        if ($mapped === []) {
            $mapped = new \stdClass();
        }

        return $this->set(
            path: $path,
            value: $mapped,
            ttlMs: $ttlMs,
            ttlS: $ttlS,
            idleTtlMs: $idleTtlMs,
            expiresAt: $expiresAt,
            nx: $nx,
            xx: $xx,
            keepTtl: $keepTtl,
            ifVersion: $ifVersion,
            consistency: $consistency,
            params: $params,
        );
    }

    /**
     * @param list<mixed>|null $params
     */
    public function merge(
        string|Bytes $path,
        mixed $value,
        ?int $ttlMs = null,
        ?int $ttlS = null,
        ?\DateTimeInterface $expiresAt = null,
        ?string $consistency = null,
        ?array $params = null,
    ): bool {
        $opts = self::buildOpts(
            ttlMs: $ttlMs,
            ttlS: $ttlS,
            expiresAt: $expiresAt,
            consistency: $consistency,
            params: $params,
        );

        return (bool) $this->call('merge', $path, $value, $opts);
    }

    /**
     * Serializes $object via TremulaMapper::toValue() and merges its fields into $path.
     *
     * @param list<mixed>|null $params
     */
    public function mergeObject(
        string|Bytes $path,
        object $object,
        ?int $ttlMs = null,
        ?int $ttlS = null,
        ?\DateTimeInterface $expiresAt = null,
        ?string $consistency = null,
        ?array $params = null,
    ): bool {
        $mapped = TremulaMapper::toValue($object);
        if ($mapped === []) {
            $mapped = new \stdClass();
        }

        return $this->merge(
            path: $path,
            value: $mapped,
            ttlMs: $ttlMs,
            ttlS: $ttlS,
            expiresAt: $expiresAt,
            consistency: $consistency,
            params: $params,
        );
    }

    /**
     * @param list<mixed>|null $params
     */
    public function del(string|Bytes $path, ?string $consistency = null, ?array $params = null): int
    {
        return (int) $this->call('del', $path, null, self::buildOpts(consistency: $consistency, params: $params));
    }

    /**
     * @param list<mixed>|null $params
     */
    public function exists(string|Bytes $path, ?string $consistency = null, ?array $params = null): bool
    {
        return (bool) $this->call('exists', $path, null, self::buildOpts(consistency: $consistency, params: $params));
    }

    /**
     * @param list<mixed>|null $params
     */
    public function type(string|Bytes $path, ?string $consistency = null, ?array $params = null): string
    {
        return (string) $this->call('type', $path, null, self::buildOpts(consistency: $consistency, params: $params));
    }

    /**
     * @return list<string>
     */
    public function children(string $path = '.', ?string $consistency = null): array
    {
        /** @var list<string> */
        return $this->call('children', $path, null, self::buildOpts(consistency: $consistency));
    }

    /**
     * @param list<mixed>|null $params
     */
    public function incr(string|Bytes $path, int $delta = 1, ?string $consistency = null, ?array $params = null): int
    {
        return (int) $this->call(
            'incr',
            $path,
            $delta === 1 ? null : $delta,
            self::buildOpts(consistency: $consistency, params: $params),
        );
    }

    /**
     * @param list<mixed>|null $params
     */
    public function decr(string|Bytes $path, int $delta = 1, ?string $consistency = null, ?array $params = null): int
    {
        return (int) $this->call(
            'decr',
            $path,
            $delta === 1 ? null : $delta,
            self::buildOpts(consistency: $consistency, params: $params),
        );
    }

    /**
     * @param list<mixed>|null $params
     */
    public function incrFloat(string|Bytes $path, float $delta, ?string $consistency = null, ?array $params = null): float
    {
        return (float) $this->call(
            'incr_float',
            $path,
            $delta,
            self::buildOpts(consistency: $consistency, params: $params),
        );
    }

    /**
     * @param list<mixed>|null $params
     */
    public function toggle(string|Bytes $path, ?string $consistency = null, ?array $params = null): bool
    {
        return (bool) $this->call('toggle', $path, null, self::buildOpts(consistency: $consistency, params: $params));
    }

    /**
     * @param list<mixed>|null $params
     */
    public function expire(
        string|Bytes $path,
        ?int $ttlMs = null,
        ?int $ttlS = null,
        ?int $idleTtlMs = null,
        ?\DateTimeInterface $expiresAt = null,
        ?string $consistency = null,
        ?array $params = null,
    ): bool {
        $opts = self::buildOpts(
            ttlMs: $ttlMs,
            ttlS: $ttlS,
            idleTtlMs: $idleTtlMs,
            expiresAt: $expiresAt,
            consistency: $consistency,
            params: $params,
        );

        return (bool) $this->call('expire', $path, null, $opts);
    }

    /**
     * @param list<mixed>|null $params
     */
    public function persist(string|Bytes $path, ?string $consistency = null, ?array $params = null): bool
    {
        return (bool) $this->call('persist', $path, null, self::buildOpts(consistency: $consistency, params: $params));
    }

    /**
     * @param list<mixed>|null $params
     */
    public function touch(string|Bytes $path, ?string $consistency = null, ?array $params = null): bool
    {
        return (bool) $this->call('touch', $path, null, self::buildOpts(consistency: $consistency, params: $params));
    }

    /**
     * @param list<mixed>|null $params
     */
    public function pttl(string|Bytes $path, ?string $consistency = null, ?array $params = null): int
    {
        return (int) $this->call('pttl', $path, null, self::buildOpts(consistency: $consistency, params: $params));
    }

    /**
     * @param list<mixed>|null $params
     */
    public function ttl(string|Bytes $path, ?string $consistency = null, ?array $params = null): int
    {
        $ms = $this->pttl($path, $consistency, $params);

        return $ms < 0 ? $ms : intdiv($ms + 500, 1000);
    }

    /**
     * @param list<Request|list<mixed>> $ops
     * @param list<array<string, mixed>> $guards
     * @return array<string, mixed>
     */
    public function batch(
        array $ops,
        array $guards = [],
        ?string $path = null,
        ?string $consistency = null,
    ): array {
        $opts = self::buildOpts(consistency: $consistency) ?? [];
        if ($guards !== []) {
            $opts['guards'] = array_values($guards);
        }

        $encodedOps = [];
        foreach ($ops as $op) {
            $encodedOps[] = $op instanceof Request ? $op->toArray() : $op;
        }

        /** @var array<string, mixed> */
        return $this->call('batch', $path, $encodedOps, $opts === [] ? null : $opts);
    }

    // --- Leases ---

    /**
     * @return array<string, mixed>
     */
    public function leaseAcquire(string $path, int $ttlMs, string $owner, ?string $consistency = null): array
    {
        $opts = self::buildOpts(ttlMs: $ttlMs, consistency: $consistency);

        /** @var array<string, mixed> */
        return $this->call('lease.acquire', $path, $owner, $opts);
    }

    /**
     * @return array<string, mixed>
     */
    public function leaseRenew(string $path, int $fence, int $ttlMs, ?string $consistency = null): array
    {
        $opts = self::buildOpts(ttlMs: $ttlMs, consistency: $consistency);

        /** @var array<string, mixed> */
        return $this->call('lease.renew', $path, $fence, $opts);
    }

    public function leaseRelease(string $path, int $fence, ?string $consistency = null): bool
    {
        return (bool) $this->call('lease.release', $path, $fence, self::buildOpts(consistency: $consistency));
    }

    // --- Lists ---

    /**
     * @param list<mixed> $values
     */
    public function listPush(string $path, array $values, bool $left = false, ?string $consistency = null): int
    {
        $opts = self::buildOpts(consistency: $consistency) ?? [];
        if ($left) {
            $opts['left'] = true;
        }

        return (int) $this->call('list.push', $path, array_values($values), $opts === [] ? null : $opts);
    }

    public function listPop(string $path, bool $left = false, ?string $consistency = null): mixed
    {
        $opts = self::buildOpts(consistency: $consistency) ?? [];
        if ($left) {
            $opts['left'] = true;
        }

        return $this->call('list.pop', $path, null, $opts === [] ? null : $opts);
    }

    /**
     * @return list<mixed>
     */
    public function listRange(string $path, int $start = 0, int $stop = -1, ?string $consistency = null): array
    {
        $opts = self::buildOpts(consistency: $consistency) ?? [];
        $opts['start'] = $start;
        $opts['stop'] = $stop;

        /** @var list<mixed> */
        return $this->call('list.range', $path, null, $opts);
    }

    public function listLen(string $path, ?string $consistency = null): int
    {
        return (int) $this->call('list.len', $path, null, self::buildOpts(consistency: $consistency));
    }

    // --- Sets ---

    /**
     * @param list<mixed> $members
     */
    public function setAdd(string $path, array $members, ?string $consistency = null): int
    {
        return (int) $this->call('set.add', $path, array_values($members), self::buildOpts(consistency: $consistency));
    }

    /**
     * @param list<mixed> $members
     */
    public function setRem(string $path, array $members, ?string $consistency = null): int
    {
        return (int) $this->call('set.rem', $path, array_values($members), self::buildOpts(consistency: $consistency));
    }

    public function setMembers(string $path, ?string $consistency = null): TremulaSet
    {
        $res = $this->call('set.members', $path, null, self::buildOpts(consistency: $consistency));
        if ($res instanceof TremulaSet) {
            return $res;
        }

        return new TremulaSet(is_array($res) ? $res : []);
    }

    public function setIsMember(string $path, mixed $member, ?string $consistency = null): bool
    {
        return (bool) $this->call('set.is_member', $path, $member, self::buildOpts(consistency: $consistency));
    }

    public function setCard(string $path, ?string $consistency = null): int
    {
        return (int) $this->call('set.card', $path, null, self::buildOpts(consistency: $consistency));
    }

    // --- Sorted Sets ---

    /**
     * Adds one member (passing $member and $score) or multiple [member, score] pairs
     * (passing an array of pairs and omitting $score).
     */
    public function zsetAdd(
        string $path,
        mixed $memberOrEntries,
        int|float|null $score = null,
        ?string $consistency = null,
    ): int {
        if ($score !== null) {
            $pairs = [[$memberOrEntries, (float) $score]];
        } elseif (is_array($memberOrEntries)) {
            $pairs = [];
            foreach ($memberOrEntries as $entry) {
                $pairs[] = [$entry[0], (float) $entry[1]];
            }
        } else {
            throw new \InvalidArgumentException('zsetAdd requires either ($member, $score) or an array of [$member, $score] pairs');
        }

        return (int) $this->call('zset.add', $path, $pairs, self::buildOpts(consistency: $consistency));
    }

    /**
     * @param list<mixed> $members
     */
    public function zsetRem(string $path, array $members, ?string $consistency = null): int
    {
        return (int) $this->call('zset.rem', $path, array_values($members), self::buildOpts(consistency: $consistency));
    }

    public function zsetScore(string $path, mixed $member, ?string $consistency = null): ?float
    {
        $res = $this->call('zset.score', $path, $member, self::buildOpts(consistency: $consistency));

        return $res === null ? null : (float) $res;
    }

    public function zsetRank(string $path, mixed $member, bool $reverse = false, ?string $consistency = null): ?int
    {
        $opts = self::buildOpts(consistency: $consistency) ?? [];
        $opts['reverse'] = $reverse;
        $res = $this->call('zset.rank', $path, $member, $opts);

        return $res === null ? null : (int) $res;
    }

    /**
     * @return list<mixed>
     */
    public function zsetRange(
        string $path,
        int $start = 0,
        int $stop = -1,
        bool $reverse = false,
        ?string $consistency = null,
    ): array {
        $opts = self::buildOpts(consistency: $consistency) ?? [];
        $opts['start'] = $start;
        $opts['stop'] = $stop;
        $opts['reverse'] = $reverse;

        /** @var list<mixed> */
        return $this->call('zset.range', $path, null, $opts);
    }

    /**
     * @return list<mixed>
     */
    public function zsetRangeByScore(
        string $path,
        int|float|null $min = null,
        int|float|null $max = null,
        ?int $limit = null,
        bool $reverse = false,
        ?string $consistency = null,
    ): array {
        $opts = self::buildOpts(consistency: $consistency) ?? [];
        if ($min !== null) {
            $opts['min'] = (float) $min;
        }
        if ($max !== null) {
            $opts['max'] = (float) $max;
        }
        if ($limit !== null) {
            $opts['limit'] = $limit;
        }
        if ($reverse) {
            $opts['reverse'] = true;
        }

        /** @var list<mixed> */
        return $this->call('zset.range_by_score', $path, null, $opts === [] ? null : $opts);
    }

    public function zsetIncr(string $path, mixed $member, int|float $delta, ?string $consistency = null): float
    {
        $opts = self::buildOpts(consistency: $consistency) ?? [];
        $opts['delta'] = (float) $delta;

        return (float) $this->call('zset.incr', $path, $member, $opts);
    }

    public function zsetCard(string $path, ?string $consistency = null): int
    {
        return (int) $this->call('zset.card', $path, null, self::buildOpts(consistency: $consistency));
    }

    /**
     * @return list<mixed>
     */
    public function zsetPopMin(string $path, ?int $count = null, ?string $consistency = null): array
    {
        $opts = self::buildOpts(consistency: $consistency) ?? [];
        if ($count !== null) {
            $opts['count'] = $count;
        }

        /** @var list<mixed> */
        return $this->call('zset.pop_min', $path, null, $opts === [] ? null : $opts);
    }

    /**
     * @return list<mixed>
     */
    public function zsetPopMax(string $path, ?int $count = null, ?string $consistency = null): array
    {
        $opts = self::buildOpts(consistency: $consistency) ?? [];
        if ($count !== null) {
            $opts['count'] = $count;
        }

        /** @var list<mixed> */
        return $this->call('zset.pop_max', $path, null, $opts === [] ? null : $opts);
    }

    // --- Streams ---

    public function streamAdd(
        string $path,
        mixed $payload = null,
        ?int $maxLen = null,
        ?int $maxAgeMs = null,
        ?string $id = null,
        ?string $consistency = null,
    ): string {
        $opts = self::buildOpts(consistency: $consistency) ?? [];
        if ($maxLen !== null) {
            $opts['max_len'] = $maxLen;
        }
        if ($maxAgeMs !== null) {
            $opts['max_age_ms'] = $maxAgeMs;
        }
        if ($id !== null) {
            $opts['id'] = $id;
        }

        return (string) $this->call('stream.add', $path, $payload, $opts === [] ? null : $opts);
    }

    /**
     * @return list<mixed>
     */
    public function streamRange(
        string $path,
        string $start = '-',
        string $stop = '+',
        ?int $count = null,
        ?string $consistency = null,
    ): array {
        $opts = self::buildOpts(consistency: $consistency) ?? [];
        $opts['start'] = $start;
        $opts['end'] = $stop;
        if ($count !== null) {
            $opts['count'] = $count;
        }

        /** @var list<mixed> */
        return $this->call('stream.range', $path, null, $opts);
    }

    public function streamLen(string $path, ?string $consistency = null): int
    {
        return (int) $this->call('stream.len', $path, null, self::buildOpts(consistency: $consistency));
    }

    public function streamTrim(
        string $path,
        ?int $maxLen = null,
        ?int $maxAgeMs = null,
        ?string $consistency = null,
    ): int {
        $opts = self::buildOpts(consistency: $consistency) ?? [];
        if ($maxLen !== null) {
            $opts['max_len'] = $maxLen;
        }
        if ($maxAgeMs !== null) {
            $opts['max_age_ms'] = $maxAgeMs;
        }

        return (int) $this->call('stream.trim', $path, null, $opts === [] ? null : $opts);
    }

    public function streamGroupCreate(
        string $path,
        string $group,
        string $start = '$',
        bool $mkstream = true,
        ?string $consistency = null,
    ): bool {
        $opts = self::buildOpts(consistency: $consistency) ?? [];
        $opts['group'] = $group;
        $opts['start'] = $start;
        if (!$mkstream) {
            $opts['mkstream'] = false;
        }

        return (bool) $this->call('stream.group.create', $path, null, $opts);
    }

    /**
     * @return list<mixed>
     */
    public function streamGroupRead(
        string $path,
        string $group,
        string $consumer,
        int $count = 10,
        ?string $consistency = null,
    ): array {
        $opts = self::buildOpts(consistency: $consistency) ?? [];
        $opts['group'] = $group;
        $opts['consumer'] = $consumer;
        $opts['count'] = $count;

        /** @var list<mixed> */
        return $this->call('stream.group.read', $path, null, $opts);
    }

    /**
     * @param list<string> $ids
     */
    public function streamGroupAck(
        string $path,
        string $group,
        array $ids,
        ?string $consistency = null,
    ): int {
        $opts = self::buildOpts(consistency: $consistency) ?? [];
        $opts['group'] = $group;

        return (int) $this->call('stream.group.ack', $path, array_values($ids), $opts);
    }

    /**
     * @return list<mixed>
     */
    public function streamGroupPending(
        string $path,
        string $group,
        ?string $consumer = null,
        ?string $consistency = null,
    ): array {
        $opts = self::buildOpts(consistency: $consistency) ?? [];
        $opts['group'] = $group;
        if ($consumer !== null) {
            $opts['consumer'] = $consumer;
        }

        /** @var list<mixed> */
        return $this->call('stream.group.pending', $path, null, $opts);
    }

    // --- Bloom, HLL, Time Series, Bitmaps ---

    public function bloomAdd(
        string $path,
        mixed $items,
        ?int $capacity = null,
        ?float $errorRate = null,
        ?string $consistency = null,
    ): int {
        $opts = self::buildOpts(consistency: $consistency) ?? [];
        if ($capacity !== null) {
            $opts['capacity'] = $capacity;
        }
        if ($errorRate !== null) {
            $opts['error_rate'] = $errorRate;
        }
        $list = is_array($items) && array_is_list($items) ? $items : [$items];

        return (int) $this->call('bloom.add', $path, $list, $opts === [] ? null : $opts);
    }

    public function bloomExists(string $path, mixed $item, ?string $consistency = null): bool
    {
        return (bool) $this->call('bloom.exists', $path, $item, self::buildOpts(consistency: $consistency));
    }

    /**
     * Returns null if there is nothing at $path.
     *
     * @return array<string, mixed>|null
     */
    public function bloomInfo(string $path, ?string $consistency = null): ?array
    {
        $res = $this->call('bloom.info', $path, null, self::buildOpts(consistency: $consistency));

        return is_array($res) ? $res : null;
    }

    /**
     * @param list<mixed> $items
     */
    public function hllAdd(string $path, array $items, ?string $consistency = null): bool
    {
        return (bool) $this->call('hll.add', $path, array_values($items), self::buildOpts(consistency: $consistency));
    }

    public function hllCount(string $path, ?string $consistency = null): int
    {
        return (int) $this->call('hll.count', $path, null, self::buildOpts(consistency: $consistency));
    }

    /**
     * @param list<string> $sources
     */
    public function hllMerge(string $path, array $sources, ?string $consistency = null): mixed
    {
        $opts = self::buildOpts(consistency: $consistency) ?? [];
        $opts['sources'] = array_values($sources);

        return $this->call('hll.merge', $path, null, $opts);
    }

    /**
     * @return list<mixed>
     */
    public function tsAdd(
        string $path,
        int|float $value,
        ?int $timestampMs = null,
        ?int $maxLen = null,
        ?int $maxAgeMs = null,
        ?string $consistency = null,
    ): array {
        $opts = self::buildOpts(consistency: $consistency) ?? [];
        if ($timestampMs !== null) {
            $opts['timestamp_ms'] = $timestampMs;
        }
        if ($maxLen !== null) {
            $opts['max_len'] = $maxLen;
        }
        if ($maxAgeMs !== null) {
            $opts['max_age_ms'] = $maxAgeMs;
        }

        /** @var list<mixed> */
        return $this->call('ts.add', $path, (float) $value, $opts === [] ? null : $opts);
    }

    /**
     * @return list<mixed>
     */
    public function tsRange(
        string $path,
        ?int $fromMs = null,
        ?int $toMs = null,
        ?string $consistency = null,
    ): array {
        $opts = self::buildOpts(consistency: $consistency) ?? [];
        if ($fromMs !== null) {
            $opts['from_ms'] = $fromMs;
        }
        if ($toMs !== null) {
            $opts['to_ms'] = $toMs;
        }

        /** @var list<mixed> */
        return $this->call('ts.range', $path, null, $opts === [] ? null : $opts);
    }

    /**
     * @return list<mixed>|null
     */
    public function tsLatest(string $path, ?string $consistency = null): ?array
    {
        $res = $this->call('ts.latest', $path, null, self::buildOpts(consistency: $consistency));

        return is_array($res) ? $res : null;
    }

    /**
     * @return list<mixed>
     */
    public function tsAggregate(
        string $path,
        string $agg,
        int $bucketMs,
        ?int $fromMs = null,
        ?int $toMs = null,
        ?string $consistency = null,
    ): array {
        $opts = self::buildOpts(consistency: $consistency) ?? [];
        $opts['agg'] = $agg;
        $opts['bucket_ms'] = $bucketMs;
        if ($fromMs !== null) {
            $opts['from_ms'] = $fromMs;
        }
        if ($toMs !== null) {
            $opts['to_ms'] = $toMs;
        }

        /** @var list<mixed> */
        return $this->call('ts.aggregate', $path, null, $opts);
    }

    public function tsLen(string $path, ?string $consistency = null): int
    {
        return (int) $this->call('ts.len', $path, null, self::buildOpts(consistency: $consistency));
    }

    public function bitGet(string $path, int $offset, ?string $consistency = null): int
    {
        $opts = self::buildOpts(consistency: $consistency) ?? [];
        $opts['offset'] = $offset;

        return (int) $this->call('bit.get', $path, null, $opts);
    }

    public function bitSet(string $path, int $offset, int $value, ?string $consistency = null): int
    {
        $opts = self::buildOpts(consistency: $consistency) ?? [];
        $opts['offset'] = $offset;

        return (int) $this->call('bit.set', $path, $value, $opts);
    }

    public function bitCount(
        string $path,
        ?int $start = null,
        ?int $end = null,
        ?string $consistency = null,
    ): int {
        $opts = self::buildOpts(consistency: $consistency) ?? [];
        if ($start !== null) {
            $opts['start'] = $start;
        }
        if ($end !== null) {
            $opts['end'] = $end;
        }

        return (int) $this->call('bit.count', $path, null, $opts === [] ? null : $opts);
    }

    /**
     * @param list<string> $sources
     */
    public function bitOp(
        string $path,
        string $op,
        array $sources,
        ?string $consistency = null,
    ): int {
        $opts = self::buildOpts(consistency: $consistency) ?? [];
        $opts['op'] = $op;
        $opts['sources'] = array_values($sources);

        return (int) $this->call('bit.op', $path, null, $opts);
    }

    // --- Secondary Indexes ---

    /**
     * @return array<string, mixed>
     */
    public function indexCreate(string $name, string $prefix, string $field): array
    {
        /** @var array<string, mixed> */
        return $this->call('index.create', $prefix, null, [
            'name' => $name,
            'field' => $field,
        ]);
    }

    public function indexDrop(string $name): bool
    {
        return (bool) $this->call('index.drop', null, null, ['name' => $name]);
    }

    /**
     * @return list<mixed>
     */
    public function indexList(): array
    {
        /** @var list<mixed> */
        return $this->call('index.list');
    }

    /**
     * @return array<mixed>
     */
    public function indexQuery(
        string $name,
        mixed $value,
        bool $includeValues = false,
        ?string $consistency = null,
    ): array {
        $opts = self::buildOpts(consistency: $consistency) ?? [];
        $opts['name'] = $name;
        if ($includeValues) {
            $opts['include_values'] = true;
        }

        /** @var array<mixed> */
        return $this->call('index.query', null, $value, $opts);
    }

    // --- Objects ---

    /**
     * Has an object do something (see guides/OBJECTS.md of the server). $path ends with the name of the method, and
     * $arguments is a map. Unless $consistency says something else, this waits until the effects are durable.
     *
     *     $client->callMethod('sales.shoes.reserve', ['quantity' => 2]);
     *
     * Throws a ClientException with the code REFUSED if the method returned an error. Nothing has changed then.
     *
     * @param array<string, mixed>|object|null $arguments Objects are mapped as by setObject()
     */
    public function callMethod(
        string $path,
        array|object|null $arguments = null,
        ?string $consistency = null,
    ): mixed {
        if (is_object($arguments) && !$arguments instanceof \stdClass) {
            $arguments = TremulaMapper::toValue($arguments);
        }
        if ($arguments === []) {
            $arguments = new \stdClass();
        }

        return $this->call('call', $path, $arguments, self::buildOpts(consistency: $consistency));
    }

    /**
     * Asks the gates whether what is at $path already would be accepted. Changes nothing.
     *
     * @return array<string, mixed>
     */
    public function gateCheck(string $path = '.', int $examples = 20): array
    {
        /** @var array<string, mixed> */
        return $this->call('gate.check', $path, null, ['examples' => $examples]);
    }

    // --- Plugins ---

    /**
     * Uploads a component or its settings. Returns the hash that pluginAttach() needs.
     */
    public function pluginPut(string|Bytes $bytes): string
    {
        $res = $this->call('plugin.put', null, is_string($bytes) ? new Bytes($bytes) : $bytes);

        return (string) $res['digest'];
    }

    /**
     * Attaches a component to the objects at $pattern, or replaces the one with the same pattern and name. $component
     * and $settings are hashes from pluginPut(). Everything that isn't given stays as it is, also with a new
     * $component. An empty text for $settings removes them.
     *
     * Returns once all nodes use it, which can take more than 30 seconds. If it validates changes, everything that is
     * there already is checked first. If any of that is refused, this throws a ClientException with the code
     * INVALIDDATA and changes nothing, unless $force is true. See guides/GATES.md of the server for what the result
     * has.
     *
     * @return array<string, mixed>
     */
    public function pluginAttach(
        string $pattern,
        string $name,
        ?string $component = null,
        ?string $settings = null,
        ?bool $report = null,
        ?int $instructions = null,
        ?bool $isolated = null,
        bool $force = false,
    ): array {
        $opts = ['pattern' => $pattern, 'name' => $name];
        if ($component !== null) {
            $opts['component'] = $component;
        }
        if ($settings !== null) {
            $opts['settings'] = $settings;
        }
        if ($report !== null) {
            $opts['mode'] = $report ? 'report' : 'enforce';
        }
        if ($instructions !== null) {
            $opts['instructions'] = $instructions;
        }
        if ($isolated !== null) {
            $opts['isolated'] = $isolated;
        }
        if ($force) {
            $opts['force'] = true;
        }

        /** @var array<string, mixed> */
        return $this->call('plugin.attach', null, null, $opts);
    }

    /**
     * Goes back to the version of a plugin that was there before.
     *
     * @return array<string, mixed>
     */
    public function pluginRollBack(string $pattern, string $name, bool $force = false): array
    {
        $opts = ['pattern' => $pattern, 'name' => $name, 'former' => true];
        if ($force) {
            $opts['force'] = true;
        }

        /** @var array<string, mixed> */
        return $this->call('plugin.attach', null, null, $opts);
    }

    /**
     * @return array<string, mixed>
     */
    public function pluginDetach(string $pattern, string $name): array
    {
        /** @var array<string, mixed> */
        return $this->call('plugin.detach', null, null, ['pattern' => $pattern, 'name' => $name]);
    }

    /**
     * What is attached, and which nodes can use it.
     *
     * @return array<string, mixed>
     */
    public function pluginList(): array
    {
        /** @var array<string, mixed> */
        return $this->call('plugin.list');
    }

    /**
     * Deletes components and settings that aren't attached, and weren't until the last change. Returns their hashes.
     *
     * @return list<string>
     */
    public function pluginPrune(): array
    {
        /** @var list<string> */
        return $this->call('plugin.prune')['deleted'];
    }

    // --- Helpers ---

    /**
     * @param list<mixed>|null $params
     * @return array<string, mixed>|null
     */
    private static function buildOpts(
        ?int $ttlMs = null,
        ?int $ttlS = null,
        ?int $idleTtlMs = null,
        ?\DateTimeInterface $expiresAt = null,
        bool $nx = false,
        bool $xx = false,
        bool $keepTtl = false,
        ?int $ifVersion = null,
        ?string $consistency = null,
        ?array $params = null,
    ): ?array {
        $opts = [];
        if ($consistency !== null) {
            $opts['consistency'] = $consistency;
        }
        if ($ttlMs !== null) {
            $opts['ttl_ms'] = $ttlMs;
        }
        if ($ttlS !== null) {
            $opts['ttl_ms'] = $ttlS * 1000;
        }
        if ($idleTtlMs !== null) {
            $opts['idle_ttl_ms'] = $idleTtlMs;
        }
        if ($expiresAt !== null) {
            $opts['expires_at'] = $expiresAt;
        }
        if ($nx) {
            $opts['nx'] = true;
        }
        if ($xx) {
            $opts['xx'] = true;
        }
        if ($keepTtl) {
            $opts['keep_ttl'] = true;
        }
        if ($ifVersion !== null) {
            $opts['if_version'] = $ifVersion;
        }
        if ($params !== null) {
            $opts['params'] = array_values($params);
        }

        return $opts === [] ? null : $opts;
    }
}
