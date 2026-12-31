<?php

declare(strict_types=1);

namespace Tremula\Tests;

use PHPUnit\Framework\TestCase;
use Tremula\Cbor;
use Tremula\Client;
use Tremula\ClusterClient;
use Tremula\Exception\ClientException;
use Tremula\Exception\NotSentException;
use Tremula\Exception\ProtocolException;
use Tremula\Exception\TremulaException;
use Tremula\Frame;
use Tremula\Request;

final class InterruptionTest extends TestCase
{
    /** @var resource */
    private $there;
    private Client $client;

    protected function setUp(): void
    {
        [$here, $this->there] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $this->client = Client::fromStream($here);
    }

    /**
     * Has a signal handler do something while $fn is waiting.
     */
    private static function interrupt(\Closure $handler, callable $fn): void
    {
        if (!function_exists('pcntl_signal')) {
            self::markTestSkipped('Needs pcntl');
        }
        $async = pcntl_async_signals(true);
        pcntl_signal(SIGALRM, $handler, false);
        // fwrite needs more than one signal: it goes on after the first one.
        $signals = proc_open(['sh', '-c', 'for i in 1 2 3 4 5 6 7 8 9; do sleep 0.3; kill -ALRM ' . getmypid() . '; done'], [], $pipes);
        try {
            $fn();
        } finally {
            pcntl_signal(SIGALRM, SIG_IGN);
            proc_terminate($signals);
            proc_close($signals);
            pcntl_signal(SIGALRM, SIG_DFL);
            pcntl_async_signals($async);
        }
    }

    public function testAnInterruptedRequestClosesTheConnection(): void
    {
        $ways = [
            fn (Client $c) => $c->get('a'),
            fn (Client $c) => $c->watch('a'),
            fn (Client $c) => $c->pipeline([new Request('get', 'a')]),
            // Nobody reads, so this only gets to write a part.
            fn (Client $c) => $c->set('a', str_repeat('x', 5_000_000)),
        ];
        foreach ($ways as $i => $way) {
            $this->setUp();
            // PHP goes on waiting until then before it calls the handler. On Linux, writing fails then, so that needs
            // to take longer than until the first signal.
            $socket = (new \ReflectionProperty(Client::class, 'socket'))->getValue($this->client);
            stream_set_timeout($socket, $i === 3 ? 1 : 0, $i === 3 ? 0 : 100_000);
            // Only once: if several handlers that had to wait throw, PHP 8.4.29 skips all catch blocks.
            $thrown = false;
            $handler = static function () use (&$thrown): void {
                if (!$thrown) {
                    $thrown = true;
                    throw new \DomainException('Interrupted');
                }
            };
            try {
                self::interrupt($handler, fn () => $way($this->client));
                self::fail('Expected an exception');
            } catch (\DomainException $e) {
                self::assertSame('Interrupted', $e->getMessage());
            }
            self::assertTrue($this->client->isClosed());
        }
    }

    public function testWhatCannotBeEncodedLeavesTheConnectionAlone(): void
    {
        try {
            $this->client->set('a', static fn (): int => 1);
            self::fail('Expected ProtocolException');
        } catch (ProtocolException) {
            self::assertFalse($this->client->isClosed());
        }
        self::assertSame([], (new \ReflectionProperty(Client::class, 'pendingIds'))->getValue($this->client));
    }

    public function testTheIdOfALaggingSubscriptionStaysTakenUntilThatHasEnded(): void
    {
        $reply = fn (int $type, int $id, mixed $value) => fwrite($this->there, (new Frame($type, $id, Cbor::encode($value)))->encode());
        $nextId = new \ReflectionProperty(Client::class, 'nextId');

        $reply(Frame::TYPE_RESPONSE, 1, ['path' => 'a']);
        $sub = $this->client->watch('a', bufferSize: 1);
        $reply(Frame::TYPE_PUSH, 1, 'one');
        $reply(Frame::TYPE_PUSH, 1, 'two');
        $reply(Frame::TYPE_RESPONSE, 2, 'pong');
        self::assertSame('pong', $this->client->ping());
        self::assertTrue($sub->isLagged());
        self::assertFalse($this->client->unsubscribe($sub));

        // 1 has more events, and 3 is the request to end it.
        $reply(Frame::TYPE_PUSH, 1, 'three');
        $reply(Frame::TYPE_RESPONSE, 4, 'pong');
        $nextId->setValue($this->client, 3);
        self::assertSame('pong', $this->client->ping());

        $reply(Frame::TYPE_RESPONSE, 3, true);
        $reply(Frame::TYPE_RESPONSE, 2, 'pong');
        $nextId->setValue($this->client, 1);
        self::assertSame('pong', $this->client->ping());
        $reply(Frame::TYPE_RESPONSE, 1, 'pong');
        $nextId->setValue($this->client, 1);
        self::assertSame('pong', $this->client->ping());
        self::assertSame('one', $sub->receive(0.1));
    }

    public function testAPipelineThatWasPartlySentDoesNotSayOtherwise(): void
    {
        // The second chunk isn't sent, because the first answer closes the client.
        $client = null;
        $client = FakeServer::create(static function (Request $request) use (&$client): mixed {
            if ($request->path === 'last') {
                (new \ReflectionProperty(Client::class, 'closed'))->setValue($client, true);
            }

            return true;
        })->connect();
        $requests = array_fill(0, Client::MAX_PIPELINE_BATCH - 1, new Request('get', 'a'));
        try {
            $client->pipeline([...$requests, new Request('get', 'last'), new Request('get', 'a')]);
            self::fail('Expected an exception');
        } catch (TremulaException $e) {
            self::assertNotInstanceOf(NotSentException::class, $e);
        }
        $this->expectException(NotSentException::class);
        $client->pipeline([new Request('get', 'a')]);
    }

    public function testAClusterClientDoesNotSayThatNothingWasSentAfterAnAttempt(): void
    {
        $ways = [
            fn (ClusterClient $c) => $c->get('a'),
            fn (ClusterClient $c) => $c->set('a', 1),
            fn (ClusterClient $c) => $c->pipeline([new Request('set', 'a', 1), new Request('get', 'b')]),
        ];
        foreach ($ways as $way) {
            $cluster = FakeCluster::start(1);
            try {
                $client = $cluster->connect();
                $cluster->failWith(...array_fill(0, 10_000, 'TRYAGAIN'));
                self::interrupt(static fn () => $client->close(), static fn () => $way($client));
                self::fail('Expected an exception');
            } catch (TremulaException $e) {
                self::assertNotInstanceOf(NotSentException::class, $e);
            } finally {
                $cluster->stop();
            }
        }
    }
}
