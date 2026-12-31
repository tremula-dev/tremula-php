<?php

declare(strict_types=1);

namespace Tremula\Tests;

use PHPUnit\Framework\TestCase;
use Tremula\Exception\NotSentException;
use Tremula\Exception\TremulaException;
use Tremula\Request;
use Tremula\Tests\Fixtures\CartItem;

final class OperationsTest extends TestCase
{
    public function testNothingIsNull(): void
    {
        $client = FakeServer::create(static fn (): mixed => null)->connect();

        self::assertNull($client->bloomInfo('a'));
        self::assertNull($client->memoryUsage('a'));
        self::assertNull($client->getAs('a', CartItem::class));

        $this->expectException(TremulaException::class);
        $this->expectExceptionMessage('Path not found: "a"');
        $client->getAsOrFail('a', CartItem::class);
    }

    public function testSomethingIsReturned(): void
    {
        $answers = [
            'bloom.info' => ['count' => 1],
            'memory.usage' => 0,
            'get' => ['sku' => 'A1', 'qty' => 2, 'unit_price' => 1.5],
        ];
        $client = FakeServer::create(static fn (Request $request): mixed => $answers[$request->op])->connect();

        self::assertSame(['count' => 1], $client->bloomInfo('a'));
        self::assertSame(0, $client->memoryUsage('a'));
        self::assertSame('A1', $client->getAsOrFail('a', CartItem::class)->sku);
    }

    public function testConsistencyOfFlushAndIndexQuery(): void
    {
        $server = FakeServer::create();
        $client = $server->connect();

        $client->flush();
        $client->flush('replicated');
        $client->indexQuery('by_color', 'red', true, 'primary');
        self::assertEquals([
            ['flush'],
            ['flush', null, null, ['consistency' => 'replicated']],
            ['index.query', null, 'red', ['name' => 'by_color', 'include_values' => true, 'consistency' => 'primary']],
        ], $server->drain());
    }

    public function testAReplyMayTakeLongerThanTheTimeoutOfSockets(): void
    {
        $cluster = FakeCluster::start(1);
        $before = ini_set('default_socket_timeout', '1');
        try {
            $client = $cluster->connect();
            $cluster->failWith('delay');
            self::assertSame(FakeServer::ANSWER, $client->pluginAttach('a.*', 'a'));
            self::assertCount(1, $cluster->drain()[0]);
        } finally {
            ini_set('default_socket_timeout', (string) $before);
            $cluster->stop();
        }
    }

    public function testAClosedClusterClientDoesNotConnectAgain(): void
    {
        $cluster = FakeCluster::start(1);
        try {
            $client = $cluster->connect();
            $view = $client->withIdentity('ada');
            $client->close();
            $ways = [
                fn () => $client->get('a'),
                fn () => $client->set('a', 1),
                fn () => $client->pipeline([new Request('get', 'a')]),
                fn () => $view->get('a'),
                fn () => $client->refresh(),
            ];
            foreach ($ways as $way) {
                try {
                    $way();
                    self::fail('Expected NotSentException');
                } catch (NotSentException $e) {
                    self::assertSame('Client is closed', $e->getMessage());
                }
            }
            self::assertSame([[]], $cluster->drain());
        } finally {
            $cluster->stop();
        }
    }
}
