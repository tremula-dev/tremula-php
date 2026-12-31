<?php

declare(strict_types=1);

namespace Tremula\Tests;

use PHPUnit\Framework\TestCase;
use Tremula\Bytes;
use Tremula\Client;
use Tremula\Exception\ClientException;
use Tremula\Exception\InvalidPathException;
use Tremula\Exception\WrongTypeException;
use Tremula\Request;
use Tremula\Tests\Fixtures\CartItem;
use Tremula\Tests\Fixtures\Session;
use Tremula\Tests\Fixtures\SessionPatch;
use Tremula\Tests\Fixtures\SessionStatus;
use Tremula\TremulaSet;

final class StandaloneIntegrationTest extends TestCase
{
    /** @var array{proc: resource, pipes: array<int, resource>, port: int}|null */
    private static ?array $server = null;
    private static int $port = 0;

    private Client $client;

    public static function setUpBeforeClass(): void
    {
        $bin = ServerHarness::binaryPath();
        if ($bin === null) {
            self::markTestSkipped('TREMULA_BIN not found; skipping live standalone integration tests');
        }

        self::$port = ServerHarness::findFreePort();
        self::$server = ServerHarness::startServer($bin, self::$port, ['--allow-unauthenticated']);
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$server !== null) {
            ServerHarness::stopProcess(self::$server);
            self::$server = null;
        }
    }

    protected function setUp(): void
    {
        if (self::$server === null) {
            self::markTestSkipped('Standalone server not running');
        }
        $this->client = new Client('127.0.0.1', self::$port);
        $this->client->flush();
    }

    protected function tearDown(): void
    {
        if (isset($this->client)) {
            $this->client->close();
        }
    }

    public function testPingHelloInfoMetricsDbsize(): void
    {
        self::assertSame('pong', $this->client->ping());
        self::assertSame('hi', $this->client->ping('hi'));

        $hello = $this->client->hello();
        self::assertIsArray($hello);

        $info = $this->client->info();
        self::assertIsArray($info);

        $metrics = $this->client->metrics();
        self::assertIsArray($metrics);

        self::assertSame(0, $this->client->dbsize());
        $this->client->set('k1', 'v1');
        self::assertGreaterThanOrEqual(1, $this->client->dbsize());
    }

    public function testTreeOperationsAndFilterQueries(): void
    {
        self::assertTrue($this->client->set('users.42', ['name' => 'Ada', 'role' => 'admin']));
        self::assertSame('Ada', $this->client->get('users.42.name'));
        self::assertTrue($this->client->exists('users.42.name'));
        self::assertSame('string', $this->client->type('users.42.name'));
        self::assertSame(['42'], $this->client->children('users'));

        // getMeta & ifVersion / nx / xx
        $meta = $this->client->getMeta('users.42.name');
        self::assertIsArray($meta);
        self::assertSame('Ada', $meta['value']);
        self::assertArrayHasKey('version', $meta);
        $version = (int) $meta['version'];

        self::assertFalse($this->client->set('users.42.name', 'Skip', nx: true));
        self::assertTrue($this->client->set('users.42.name', 'Grace', xx: true, ifVersion: $version));
        self::assertSame('Grace', $this->client->get('users.42.name'));
        self::assertFalse($this->client->set('users.42.name', 'Stale', ifVersion: $version));

        // merge
        self::assertTrue($this->client->merge('users.42', ['active' => true]));
        self::assertEquals(['name' => 'Grace', 'role' => 'admin', 'active' => true], $this->client->get('users.42'));

        // Binary bytes & DateTimeImmutable round-trip
        $blob = new Bytes("\x00\x01\x02\xffbinary");
        $this->client->set('meta.blob', $blob);
        $gotBlob = $this->client->get('meta.blob');
        self::assertInstanceOf(Bytes::class, $gotBlob);
        self::assertTrue($blob->equals($gotBlob));

        $ts = new \DateTimeImmutable('2026-06-15T12:30:00Z', new \DateTimeZone('UTC'));
        $this->client->set('meta.created', $ts);
        $gotTs = $this->client->get('meta.created');
        self::assertInstanceOf(\DateTimeImmutable::class, $gotTs);
        self::assertSame('2026-06-15T12:30:00+00:00', $gotTs->format(\DateTimeInterface::ATOM));

        // Filter query: cart[?(@.qty > 1)].sku
        $this->client->set('cart', [
            ['sku' => 'A1', 'qty' => 1],
            ['sku' => 'B2', 'qty' => 3],
            ['sku' => 'C3', 'qty' => 2],
        ]);
        self::assertSame(['B2', 'C3'], $this->client->get('cart[?(@.qty > 1)].sku'));

        // del
        self::assertSame(1, $this->client->del('users.42.role'));
        self::assertFalse($this->client->exists('users.42.role'));
    }

    public function testObjectMappingSetMergeIncrAndGetAs(): void
    {
        self::assertNull($this->client->getAs('sessions.missing', Session::class));

        $createdAt = new \DateTimeImmutable('2026-07-01T08:15:30Z', new \DateTimeZone('UTC'));
        $token = new Bytes("\xde\xad\xbe\xef");

        $session = new Session(
            userId: 'user-42',
            views: 0,
            status: SessionStatus::Active,
            cart: [
                new CartItem(sku: 'SKU-1', qty: 2, unitPrice: 14.5),
                new CartItem(sku: 'SKU-2', qty: 1, unitPrice: 99.0),
            ],
            tags: new TremulaSet(['vip', 'beta']),
            token: $token,
            createdAt: $createdAt,
            localOnly: 'do-not-store',
        );

        self::assertTrue($this->client->setObject('sessions.s1', $session, ttlMs: 60_000));
        self::assertFalse($this->client->setObject('sessions.s1', $session, nx: true));

        // Wire field renaming & ignore check
        self::assertSame('user-42', $this->client->get('sessions.s1.user_id'));
        self::assertFalse($this->client->exists('sessions.s1.localOnly'));

        // Surgical atomic increment on a nested DTO field
        self::assertSame(1, $this->client->incr('sessions.s1.views'));

        $loaded = $this->client->getAs('sessions.s1', Session::class);
        self::assertInstanceOf(Session::class, $loaded);
        self::assertSame('user-42', $loaded->userId);
        self::assertSame(1, $loaded->views);
        self::assertSame(SessionStatus::Active, $loaded->status);
        self::assertCount(2, $loaded->cart);
        self::assertInstanceOf(CartItem::class, $loaded->cart[0]);
        self::assertSame('SKU-1', $loaded->cart[0]->sku);
        self::assertSame(2, $loaded->cart[0]->qty);
        self::assertEqualsWithDelta(14.5, $loaded->cart[0]->unitPrice, 1e-9);
        self::assertInstanceOf(CartItem::class, $loaded->cart[1]);
        self::assertSame('SKU-2', $loaded->cart[1]->sku);
        self::assertInstanceOf(TremulaSet::class, $loaded->tags);
        self::assertTrue($loaded->tags->contains('vip'));
        self::assertTrue($loaded->tags->contains('beta'));
        self::assertInstanceOf(Bytes::class, $loaded->token);
        self::assertTrue($token->equals($loaded->token));
        self::assertInstanceOf(\DateTimeImmutable::class, $loaded->createdAt);
        self::assertSame('2026-07-01T08:15:30+00:00', $loaded->createdAt->format(\DateTimeInterface::ATOM));
        self::assertSame('ephemeral', $loaded->localOnly);

        // Partial mergeObject updates only initialized fields while preserving views & cart
        $patch = new SessionPatch();
        $patch->status = SessionStatus::Idle;
        self::assertTrue($this->client->mergeObject('sessions.s1', $patch));

        $afterMerge = $this->client->getAs('sessions.s1', Session::class);
        self::assertInstanceOf(Session::class, $afterMerge);
        self::assertSame('user-42', $afterMerge->userId);
        self::assertSame(1, $afterMerge->views);
        self::assertSame(SessionStatus::Idle, $afterMerge->status);
        self::assertCount(2, $afterMerge->cart);
    }

    public function testCountersToggleAndTtl(): void
    {
        self::assertSame(1, $this->client->incr('cnt'));
        self::assertSame(6, $this->client->incr('cnt', 5));
        self::assertSame(5, $this->client->decr('cnt'));
        self::assertSame(3, $this->client->decr('cnt', 2));

        self::assertEqualsWithDelta(1.5, $this->client->incrFloat('flt', 1.5), 1e-9);
        self::assertEqualsWithDelta(3.75, $this->client->incrFloat('flt', 2.25), 1e-9);

        self::assertTrue($this->client->toggle('flag'));
        self::assertFalse($this->client->toggle('flag'));

        // TTL, expire, persist, touch
        $this->client->set('ephemeral', 'val', ttlMs: 30_000);
        $pttl = $this->client->pttl('ephemeral');
        self::assertGreaterThan(0, $pttl);
        self::assertLessThanOrEqual(30_000, $pttl);
        self::assertGreaterThan(0, $this->client->ttl('ephemeral'));

        self::assertTrue($this->client->touch('ephemeral'));
        self::assertTrue($this->client->persist('ephemeral'));
        self::assertSame(-1, $this->client->pttl('ephemeral'));

        self::assertTrue($this->client->expire('ephemeral', ttlMs: 15_000));
        self::assertGreaterThan(0, $this->client->pttl('ephemeral'));
    }

    public function testBatchWithPassingAndFailingGuards(): void
    {
        $this->client->set('acct.bal', 100);
        $meta = $this->client->getMeta('acct.bal');
        self::assertIsArray($meta);
        $ver = (int) $meta['version'];

        $ok = $this->client->batch(
            ops: [
                new Request('decr', 'acct.bal', 25),
                new Request('set', 'acct.last_op', 'withdraw'),
            ],
            guards: [['path' => 'acct.bal', 'op' => 'version', 'value' => $ver]],
            path: 'acct',
        );
        self::assertTrue($ok['committed']);
        self::assertSame([75, true], $ok['results']);
        self::assertSame(75, $this->client->get('acct.bal'));
        self::assertSame('withdraw', $this->client->get('acct.last_op'));

        // Failing guard with stale version
        $fail = $this->client->batch(
            ops: [new Request('set', 'acct.bal', 999)],
            guards: [['path' => 'acct.bal', 'op' => 'version', 'value' => $ver]],
            path: 'acct',
        );
        self::assertFalse($fail['committed']);
        self::assertSame(0, $fail['failed_guard']);
        self::assertSame(75, $this->client->get('acct.bal'));
    }

    public function testLeases(): void
    {
        $acq = $this->client->leaseAcquire('locks.job1', 10_000, 'worker-1');
        self::assertTrue($acq['acquired']);
        $fence = (int) $acq['fence'];
        self::assertGreaterThan(0, $fence);

        // Competing worker cannot acquire while held
        $comp = $this->client->leaseAcquire('locks.job1', 10_000, 'worker-2');
        self::assertFalse($comp['acquired']);

        // Renew with valid fence (returns a new fence token)
        $ren = $this->client->leaseRenew('locks.job1', $fence, 20_000);
        self::assertTrue($ren['renewed']);
        $newFence = (int) $ren['fence'];
        self::assertGreaterThan($fence, $newFence);

        // Release using renewed fence
        self::assertTrue($this->client->leaseRelease('locks.job1', $newFence));
        self::assertFalse($this->client->leaseRelease('locks.job1', $newFence));
    }

    public function testListsSetsAndSortedSets(): void
    {
        // Lists
        self::assertSame(2, $this->client->listPush('q', ['a', 'b']));
        self::assertSame(3, $this->client->listPush('q', ['z'], left: true));
        self::assertSame(3, $this->client->listLen('q'));
        self::assertSame(['z', 'a', 'b'], $this->client->listRange('q', 0, -1));
        self::assertSame('z', $this->client->listPop('q', left: true));
        self::assertSame('b', $this->client->listPop('q'));

        // Sets (CBOR Tag 258)
        self::assertSame(3, $this->client->setAdd('tags', ['php', 'cbor', 'tremula']));
        self::assertSame(3, $this->client->setCard('tags'));
        self::assertTrue($this->client->setIsMember('tags', 'php'));
        self::assertFalse($this->client->setIsMember('tags', 'missing'));

        $members = $this->client->setMembers('tags');
        self::assertInstanceOf(TremulaSet::class, $members);
        self::assertCount(3, $members);
        self::assertTrue($members->contains('php'));
        self::assertTrue($members->contains('cbor'));
        self::assertTrue($members->contains('tremula'));

        self::assertSame(1, $this->client->setRem('tags', ['cbor']));
        self::assertSame(2, $this->client->setCard('tags'));

        // Sorted Sets
        self::assertSame(1, $this->client->zsetAdd('lb', 'alice', 10.0));
        self::assertSame(2, $this->client->zsetAdd('lb', [['bob', 25.5], ['carol', 15.0]]));
        self::assertSame(3, $this->client->zsetCard('lb'));
        self::assertEqualsWithDelta(25.5, $this->client->zsetScore('lb', 'bob'), 1e-9);
        self::assertSame(0, $this->client->zsetRank('lb', 'alice'));
        self::assertSame(0, $this->client->zsetRank('lb', 'bob', reverse: true));

        $range = $this->client->zsetRange('lb', 0, -1);
        self::assertCount(3, $range);
        self::assertSame('alice', $range[0]['member']);
        self::assertEqualsWithDelta(10.0, $range[0]['score'], 1e-9);

        $byScore = $this->client->zsetRangeByScore('lb', 10.0, 20.0);
        self::assertCount(2, $byScore);

        self::assertEqualsWithDelta(30.0, $this->client->zsetIncr('lb', 'alice', 20.0), 1e-9);
        self::assertSame(1, $this->client->zsetRem('lb', ['carol']));
        $poppedMin = $this->client->zsetPopMin('lb', 1);
        self::assertCount(1, $poppedMin);
        self::assertSame('bob', $poppedMin[0]['member']);
        $poppedMax = $this->client->zsetPopMax('lb', 1);
        self::assertCount(1, $poppedMax);
        self::assertSame('alice', $poppedMax[0]['member']);
    }

    public function testStreamsAndConsumerGroups(): void
    {
        $id1 = $this->client->streamAdd('events', ['type' => 'signup', 'u' => 1]);
        $id2 = $this->client->streamAdd('events', ['type' => 'click', 'u' => 1]);
        $id3 = $this->client->streamAdd('events', ['type' => 'buy', 'u' => 1]);

        self::assertSame(3, $this->client->streamLen('events'));
        $entries = $this->client->streamRange('events', '-', '+');
        self::assertCount(3, $entries);

        self::assertTrue($this->client->streamGroupCreate('events', 'workers', start: '0'));
        $read = $this->client->streamGroupRead('events', 'workers', 'c1', count: 2);
        self::assertCount(2, $read);

        $pending = $this->client->streamGroupPending('events', 'workers', 'c1');
        self::assertCount(2, $pending);

        $acked = $this->client->streamGroupAck('events', 'workers', [$id1, $id2]);
        self::assertSame(2, $acked);

        $pendingAfter = $this->client->streamGroupPending('events', 'workers', 'c1');
        self::assertCount(0, $pendingAfter);

        $trimmed = $this->client->streamTrim('events', maxLen: 2);
        self::assertSame(1, $trimmed);
        self::assertSame(2, $this->client->streamLen('events'));
        self::assertNotEmpty($id3);
    }

    public function testBloomHllTimeSeriesBitmapsAndIndexes(): void
    {
        // Bloom
        self::assertSame(2, $this->client->bloomAdd('bf', ['alpha', 'beta'], capacity: 1000, errorRate: 0.01));
        self::assertTrue($this->client->bloomExists('bf', 'alpha'));
        self::assertFalse($this->client->bloomExists('bf', 'gamma'));
        $bfInfo = $this->client->bloomInfo('bf');
        self::assertIsArray($bfInfo);

        // HLL
        self::assertTrue($this->client->hllAdd('hll.a', ['u1', 'u2', 'u3']));
        self::assertTrue($this->client->hllAdd('hll.b', ['u3', 'u4', 'u5']));
        self::assertGreaterThanOrEqual(3, $this->client->hllCount('hll.a'));
        $this->client->hllMerge('hll.all', ['hll.a', 'hll.b']);
        self::assertGreaterThanOrEqual(5, $this->client->hllCount('hll.all'));

        // Time series + aggregate
        $this->client->tsAdd('cpu', 10.0, timestampMs: 1000);
        $this->client->tsAdd('cpu', 30.0, timestampMs: 1500);
        $this->client->tsAdd('cpu', 50.0, timestampMs: 2500);
        self::assertSame(3, $this->client->tsLen('cpu'));
        self::assertCount(3, $this->client->tsRange('cpu', 1000, 3000));
        $latest = $this->client->tsLatest('cpu');
        self::assertIsArray($latest);
        self::assertEqualsWithDelta(50.0, $latest[1], 1e-9);
        $agg = $this->client->tsAggregate('cpu', 'avg', 1000, 1000, 3000);
        self::assertGreaterThanOrEqual(2, count($agg));

        // Bitmaps
        self::assertSame(0, $this->client->bitSet('bm.a', 1, 1));
        self::assertSame(0, $this->client->bitSet('bm.a', 3, 1));
        self::assertSame(1, $this->client->bitGet('bm.a', 1));
        self::assertSame(0, $this->client->bitGet('bm.a', 2));
        self::assertSame(2, $this->client->bitCount('bm.a'));

        $this->client->bitSet('bm.b', 3, 1);
        $this->client->bitSet('bm.b', 5, 1);
        $this->client->bitOp('bm.and', 'and', ['bm.a', 'bm.b']);
        self::assertSame(1, $this->client->bitCount('bm.and'));

        // Secondary indexes
        $this->client->set('people.1', ['name' => 'Ada', 'city' => 'London']);
        $this->client->set('people.2', ['name' => 'Grace', 'city' => 'NYC']);
        $this->client->set('people.3', ['name' => 'Alan', 'city' => 'London']);

        $created = $this->client->indexCreate('by_city', 'people', 'city');
        self::assertIsArray($created);
        $list = $this->client->indexList();
        self::assertNotEmpty($list);

        $matches = $this->client->indexQuery('by_city', 'London');
        self::assertCount(2, $matches);
        $withVals = $this->client->indexQuery('by_city', 'NYC', includeValues: true);
        self::assertCount(1, $withVals);

        self::assertTrue($this->client->indexDrop('by_city'));

        // Memory & shard introspection
        self::assertGreaterThan(0, $this->client->memoryUsage('people.1'));
        self::assertIsArray($this->client->memoryStats());
        self::assertIsArray($this->client->memoryTop(5));
        self::assertTrue($this->client->shardSetDepth('sessions', 2));
        self::assertSame(2, $this->client->shardRules()['sessions'] ?? null);
        self::assertSame(140, $this->client->shardRoute('sessions.s1.user')['slot'] ?? null);
        self::assertTrue($this->client->shardDelDepth('sessions'));
        self::assertIsArray($this->client->shardStats());
    }

    public function testPreparePathPipelineAndNoReply(): void
    {
        $this->client->set('profile.name', 'Linus');
        $handle = $this->client->preparePath('profile.name');
        self::assertInstanceOf(Bytes::class, $handle);
        self::assertSame(6, $handle->length());
        self::assertStringStartsWith('PH', $handle->getData());
        self::assertSame('Linus', $this->client->get($handle));

        $this->client->set($handle, 'Ken');
        self::assertSame('Ken', $this->client->get('profile.name'));

        // Pipeline
        $results = $this->client->pipeline([
            new Request('set', 'p.a', 10),
            new Request('incr', 'p.a', 5),
            new Request('get', 'p.a'),
            new Request('ping', null, 'ok'),
        ]);
        self::assertSame([true, 15, 15, 'ok'], $results);

        // NO_REPLY
        $this->client->sendNoReply('incr', 'hits');
        $this->client->sendNoReply('incr', 'hits', 4);
        self::assertSame(5, $this->client->get('hits'));
    }

    public function testLiveSubscriptionsWatchStreamFollowLiveQuery(): void
    {
        // watch (interleaved on same connection!)
        $watchSub = $this->client->watch('watched');
        self::assertIsArray($watchSub->getAck());
        self::assertFalse($watchSub->isClosed());

        $this->client->set('watched.x', 42);
        $ev = $watchSub->receive(2.0);
        self::assertIsArray($ev);
        self::assertSame('watch', $ev['kind']);
        self::assertSame('watched.x', $ev['path']);
        self::assertSame(42, $ev['value']);
        self::assertTrue($this->client->unsubscribe($watchSub));
        self::assertTrue($watchSub->isClosed());
        self::assertFalse($this->client->unsubscribe($watchSub));

        // streamFollow
        $streamSub = $this->client->streamFollow('live_stream', after: '$');
        $addedId = $this->client->streamAdd('live_stream', ['msg' => 'hello']);
        $sev = $streamSub->receive(2.0);
        self::assertIsArray($sev);
        self::assertSame('stream', $sev['kind']);
        self::assertSame($addedId, $sev['id']);
        self::assertSame(['msg' => 'hello'], $sev['payload']);
        self::assertTrue($this->client->unsubscribe($streamSub));

        // liveQuery
        $this->client->set('items', [
            ['id' => 1, 'hot' => false],
            ['id' => 2, 'hot' => true],
        ]);
        $lqSub = $this->client->liveQuery('items[?(@.hot == true)].id');
        self::assertIsArray($lqSub->getAck());

        $this->client->set('items[0].hot', true);
        $lqEv = $lqSub->receive(2.0);
        self::assertIsArray($lqEv);
        self::assertSame('live_query', $lqEv['kind']);
        self::assertTrue($this->client->unsubscribe($lqSub));
    }

    public function testErrorHandling(): void
    {
        $this->client->set('scalar', 'hello');
        try {
            $this->client->listPush('scalar', ['x']);
            self::fail('Expected WrongTypeException');
        } catch (WrongTypeException $e) {
            self::assertSame('WRONGTYPE', $e->getErrorCode());
            self::assertNotEmpty($e->getDetail());
        }

        try {
            $this->client->get('bad[[[path');
            self::fail('Expected InvalidPathException');
        } catch (InvalidPathException $e) {
            self::assertSame('INVALIDPATH', $e->getErrorCode());
            self::assertNotEmpty($e->getDetail());
        }
    }

    public function testAclAuthentication(): void
    {
        $bin = ServerHarness::binaryPath();
        self::assertNotNull($bin);
        $authPort = ServerHarness::findFreePort();
        $authServer = ServerHarness::startServer(
            $bin,
            $authPort,
            ['--acl=secret:admin:*=rwsa'],
            authToken: 'secret',
        );

        try {
            // Unauthenticated client cannot run commands
            $unauth = new Client('127.0.0.1', $authPort);
            try {
                try {
                    $unauth->set('k', 'v');
                    self::fail('Expected auth error');
                } catch (ClientException $e) {
                    self::assertNotEmpty($e->getErrorCode());
                }

                // Wrong token fails
                try {
                    $unauth->auth('wrong-token');
                    self::fail('Expected invalid token error');
                } catch (ClientException $e) {
                    self::assertNotEmpty($e->getErrorCode());
                }

                // Valid token succeeds
                $authRes = $unauth->auth('secret');
                self::assertIsArray($authRes);
                self::assertTrue($unauth->set('k', 'v'));
                self::assertSame('v', $unauth->get('k'));
            } finally {
                $unauth->close();
            }

            // Auto-auth via constructor token
            $authed = new Client('127.0.0.1', $authPort, token: 'secret');
            try {
                self::assertSame('v', $authed->get('k'));
            } finally {
                $authed->close();
            }
        } finally {
            ServerHarness::stopProcess($authServer);
        }
    }
}
