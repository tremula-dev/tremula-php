<?php

declare(strict_types=1);

namespace Tremula\Tests;

use PHPUnit\Framework\TestCase;
use Tremula\Bytes;
use Tremula\ClusterClient;
use Tremula\Request;
use Tremula\Tests\Fixtures\CartItem;
use Tremula\Tests\Fixtures\Session;
use Tremula\Tests\Fixtures\SessionPatch;
use Tremula\Tests\Fixtures\SessionStatus;
use Tremula\TremulaSet;

final class ClusterIntegrationTest extends TestCase
{
    public function testThreeNodeClusterRoutingPipelineAndFailover(): void
    {
        $bin = ServerHarness::binaryPath();
        if ($bin === null) {
            self::markTestSkipped('TREMULA_BIN not found; skipping live cluster integration tests');
        }

        $tmpDir = ServerHarness::makeTempDir('tremula_cluster_php_');
        $storeDir = $tmpDir . DIRECTORY_SEPARATOR . 'store';
        mkdir($storeDir, 0755, true);

        $ports = [
            ServerHarness::findFreePort(),
            ServerHarness::findFreePort(),
            ServerHarness::findFreePort(),
        ];

        $nodes = [];
        $cluster = null;

        try {
            foreach ($ports as $idx => $port) {
                $journalDir = $tmpDir . DIRECTORY_SEPARATOR . "journal_{$idx}";
                $nodes[$idx] = ServerHarness::startServer($bin, $port, [
                    "--store=file://{$storeDir}",
                    "--journal={$journalDir}",
                    '--node-name=node-' . ($idx + 1),
                    '--shard-depth=sessions=2',
                    '--failover-timeout=200',
                    '--allow-unauthenticated',
                ]);
            }

            $seeds = array_map(static fn (int $p): array => ['127.0.0.1', $p], $ports);
            $cluster = new ClusterClient($seeds, writeTimeout: 15.0);

            // Wait until all 3 nodes are visible and topology has settled
            $deadline = microtime(true) + 15.0;
            while (microtime(true) < $deadline) {
                if (count($cluster->getNodes()) === 3) {
                    break;
                }
                usleep(50_000);
                $cluster->refresh();
            }

            self::assertCount(3, $cluster->getNodes());
            self::assertGreaterThanOrEqual(1, $cluster->getEpoch());

            // Shard-depth routing checks matching official vectors
            $router = $cluster->getRouter();
            self::assertSame(256, $router->getSlotCount());
            self::assertSame(99, $router->route('counter'));
            self::assertSame(51, $router->route('users.42.name'));
            self::assertSame(140, $router->route('sessions.s1.user'));
            self::assertSame(165, $router->route('sessions.s2'));

            // Durable and replicated writes + read-your-writes
            self::assertTrue($cluster->set('sessions.s1.user', 'ada', consistency: 'durable'));
            self::assertSame('ada', $cluster->get('sessions.s1.user'));

            self::assertTrue($cluster->set('sessions.s2.user', 'grace', consistency: 'replicated'));
            self::assertSame('grace', $cluster->get('sessions.s2.user'));

            self::assertTrue($cluster->set('users.42.name', 'alan', consistency: 'durable'));
            self::assertSame('alan', $cluster->get('users.42.name'));

            // Multi-slot pipeline preserving order across nodes
            $pipeResults = $cluster->pipeline([
                new Request('set', 'sessions.s1.score', 10, ['consistency' => 'replicated']),
                new Request('set', 'sessions.s2.score', 20, ['consistency' => 'replicated']),
                new Request('incr', 'sessions.s1.score', 5, ['consistency' => 'replicated']),
                new Request('get', 'sessions.s1.score'),
                new Request('get', 'sessions.s2.score'),
                new Request('get', 'users.42.name'),
            ]);
            self::assertSame([true, true, 15, 15, 20, 'alan'], $pipeResults);

            // Kill 1 node (SIGKILL) and verify automatic failover retry + data survival
            ServerHarness::killProcess($nodes[2]);
            unset($nodes[2]);

            // Perform writes across multiple slots (some owned by killed node) & verify retries succeed
            for ($i = 0; $i < 12; $i++) {
                $key = "sessions.failover_{$i}.val";
                self::assertTrue($cluster->set($key, $i, consistency: 'replicated'));
                self::assertSame($i, $cluster->get($key));
            }

            // Existing durable/replicated values remain readable after failover
            self::assertSame('ada', $cluster->get('sessions.s1.user'));
            self::assertSame('grace', $cluster->get('sessions.s2.user'));
            self::assertSame(15, $cluster->get('sessions.s1.score'));
            self::assertSame(20, $cluster->get('sessions.s2.score'));

            // Idempotent increment after failover
            self::assertSame(1, $cluster->incr('counter', 1, consistency: 'replicated'));
            self::assertSame(2, $cluster->incr('counter', 1, consistency: 'durable'));

            // Object mapping over ClusterClient (setObject -> surgical incr -> getAs -> mergeObject)
            self::assertNull($cluster->getAs('sessions.nonexistent', Session::class));

            $createdAt = new \DateTimeImmutable('2026-08-10T10:00:00Z', new \DateTimeZone('UTC'));
            $token = new Bytes("\xca\xfe\xba\xbe");
            $sessionDto = new Session(
                userId: 'ada',
                views: 0,
                status: SessionStatus::Active,
                cart: [
                    new CartItem(sku: 'BOOK-1', qty: 1, unitPrice: 29.95),
                    new CartItem(sku: 'PEN-2', qty: 3, unitPrice: 2.5),
                ],
                tags: new TremulaSet(['cluster', 'php']),
                token: $token,
                createdAt: $createdAt,
            );

            self::assertTrue($cluster->setObject('sessions.s1', $sessionDto, consistency: 'replicated'));
            self::assertSame(1, $cluster->incr('sessions.s1.views', 1, consistency: 'replicated'));

            $loaded = $cluster->getAs('sessions.s1', Session::class);
            self::assertInstanceOf(Session::class, $loaded);
            self::assertSame('ada', $loaded->userId);
            self::assertSame(1, $loaded->views);
            self::assertSame(SessionStatus::Active, $loaded->status);
            self::assertCount(2, $loaded->cart);
            self::assertInstanceOf(CartItem::class, $loaded->cart[0]);
            self::assertSame('BOOK-1', $loaded->cart[0]->sku);
            self::assertSame(1, $loaded->cart[0]->qty);
            self::assertEqualsWithDelta(29.95, $loaded->cart[0]->unitPrice, 1e-9);
            self::assertInstanceOf(CartItem::class, $loaded->cart[1]);
            self::assertSame('PEN-2', $loaded->cart[1]->sku);
            self::assertSame(3, $loaded->cart[1]->qty);
            self::assertInstanceOf(TremulaSet::class, $loaded->tags);
            self::assertTrue($loaded->tags->contains('cluster'));
            self::assertInstanceOf(Bytes::class, $loaded->token);
            self::assertTrue($token->equals($loaded->token));
            self::assertSame('2026-08-10T10:00:00+00:00', $loaded->createdAt?->format(\DateTimeInterface::ATOM));

            $patch = new SessionPatch();
            $patch->status = SessionStatus::Idle;
            self::assertTrue($cluster->mergeObject('sessions.s1', $patch, consistency: 'replicated'));

            $updated = $cluster->getAs('sessions.s1', Session::class);
            self::assertInstanceOf(Session::class, $updated);
            self::assertSame(SessionStatus::Idle, $updated->status);
            self::assertSame(1, $updated->views);
            self::assertCount(2, $updated->cart);
        } finally {
            if ($cluster !== null) {
                $cluster->close();
            }
            foreach ($nodes as $node) {
                ServerHarness::stopProcess($node);
            }
            ServerHarness::removeDir($tmpDir);
        }
    }
}
