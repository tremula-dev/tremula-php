<?php

declare(strict_types=1);

namespace Tremula\Tests;

use PHPUnit\Framework\TestCase;
use Tremula\Bytes;
use Tremula\Cbor;
use Tremula\Client;
use Tremula\ConnectionOperationsTrait;
use Tremula\Exception\ProtocolException;
use Tremula\IdentifiedClient;
use Tremula\IdentifiedClusterClient;
use Tremula\OperationsTrait;
use Tremula\Request;
use Tremula\Tests\Fixtures\CartItem;
use Tremula\Tests\Fixtures\SessionStatus;

final class IdentityTest extends TestCase
{
    private const ADA = ['user' => 17, 'roles' => ['a']];

    /** For parameters that need something special. */
    private const ARGUMENTS = [
        'ops' => [['get', 'a']],
        'memberOrEntries' => [['a', 1]],
        'className' => CartItem::class,
    ];

    private ?FakeCluster $cluster = null;

    protected function tearDown(): void
    {
        $this->cluster?->stop();
    }

    /**
     * @param list<class-string> $traits
     * @param \Closure(): list<list<mixed>> $drain
     */
    private static function assertEverythingIdentified(object $view, array $traits, \Closure $drain): void
    {
        $count = 0;
        foreach ($traits as $trait) {
            foreach ((new \ReflectionClass($trait))->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
                if ($method->isAbstract()) {
                    continue;
                }
                $name = $method->getName();
                $arguments = [];
                foreach ($method->getParameters() as $parameter) {
                    if (!$parameter->isOptional()) {
                        $arguments[] = self::ARGUMENTS[$parameter->getName()] ?? match (explode('|', ltrim((string) $parameter->getType(), '?'))[0]) {
                            'int', 'float' => 5,
                            'array' => ['a'],
                            'object' => new CartItem('A1', 1, 1.0),
                            default => 'a',
                        };
                    }
                }
                try {
                    @$view->$name(...$arguments);
                } catch (\TypeError|\InvalidArgumentException|ProtocolException) {
                    // The fake answer doesn't suit all of them.
                }
                $requests = $drain();
                self::assertNotSame([], $requests, "{$name} hasn't sent anything");
                foreach ($requests as $request) {
                    self::assertSame(self::ADA, $request[3]['identity'] ?? null, "{$name} has lost the identity");
                    if ($name === 'batch') {
                        self::assertSame([['get', 'a']], $request[2]);
                    }
                }
                $count++;
            }
        }
        self::assertGreaterThan(90, $count);
    }

    public function testAllOperationsOfAConnectionHaveTheIdentity(): void
    {
        $server = FakeServer::create();
        self::assertEverythingIdentified(
            $server->connect()->withIdentity(self::ADA),
            [OperationsTrait::class, ConnectionOperationsTrait::class],
            $server->drain(...),
        );
    }

    public function testAllOperationsOfAClusterClientHaveTheIdentity(): void
    {
        $this->cluster = $cluster = FakeCluster::start(2);
        self::assertEverythingIdentified(
            $cluster->connect()->withIdentity(self::ADA),
            [OperationsTrait::class],
            static fn (): array => array_merge(...$cluster->drain()),
        );
    }

    public function testOtherWaysOfSending(): void
    {
        $server = FakeServer::create();
        $view = $server->connect()->withIdentity('ada');
        $view->get('a.$0', 'primary', ['b']);
        $view->call(new Request('get', 'a'), forwarded: true);
        $view->pipeline([new Request('exists', 'a'), new Request('set', 'b', 1, ['nx' => true])]);
        $view->subscribe(new Request('watch', 'a'));
        $view->sendNoReply('incr', 'a');
        $view->sendNoReply(new Request('incr', 'a'));
        self::assertSame([
            ['get', 'a.$0', null, ['consistency' => 'primary', 'params' => ['b'], 'identity' => 'ada']],
            ['get', 'a', null, ['identity' => 'ada']],
            ['exists', 'a', null, ['identity' => 'ada']],
            ['set', 'b', 1, ['nx' => true, 'identity' => 'ada']],
            ['watch', 'a', null, ['identity' => 'ada']],
            ['incr', 'a', null, ['identity' => 'ada']],
            ['incr', 'a', null, ['identity' => 'ada']],
        ], $server->drain());
    }

    public function testTheViewWins(): void
    {
        $server = FakeServer::create();
        $view = $server->connect()->withIdentity('ada');
        foreach (['bob', null] as $other) {
            $request = new Request('get', 'a', null, ['identity' => $other]);
            $view->call('get', 'a', null, ['identity' => $other]);
            $view->call($request);
            $view->pipeline([$request]);
            $view->sendNoReply($request);
            $view->subscribe($request);
            self::assertSame(array_fill(0, 5, ['get', 'a', null, ['identity' => 'ada']]), $server->drain());
            self::assertSame(['identity' => $other], $request->opts);
        }
    }

    public function testNullIsRuledOutByTheTypeOfAClient(): void
    {
        $this->expectException(\TypeError::class);
        /** @phpstan-ignore argument.type */
        FakeServer::create()->connect()->withIdentity(null);
    }

    public function testNullIsRuledOutByTheTypeOfAClusterClient(): void
    {
        $this->cluster = FakeCluster::start(1);
        $client = $this->cluster->connect();
        $this->expectException(\TypeError::class);
        /** @phpstan-ignore argument.type */
        $client->withIdentity(null);
    }

    public function testItCanBeAnythingElse(): void
    {
        $server = FakeServer::create();
        $client = $server->connect();
        $identities = [
            [false, false], [0, 0], ['', ''], [1.5, 1.5], [[], []], [['a'], ['a']], [new Bytes("\xff"), new Bytes("\xff")],
            [new CartItem('A1', 1, 2.5), ['sku' => 'A1', 'qty' => 1, 'unit_price' => 2.5]], [SessionStatus::Active, 'active'],
        ];
        foreach ($identities as [$identity, $sent]) {
            $client->withIdentity($identity)->get('a');
            self::assertEquals([['get', 'a', null, ['identity' => $sent]]], $server->drain());
        }
        // An empty map stays one.
        foreach ([new \stdClass(), new class () {}] as $empty) {
            self::assertStringEndsWith("\xa0", (new \Tremula\Identity($empty))->on(new Request('get', 'a'))->encode());
        }
        $this->expectException(ProtocolException::class);
        $client->withIdentity([static fn (): int => 1]);
    }

    public function testItDoesNotChangeAfterwards(): void
    {
        $server = FakeServer::create();
        $user = new \stdClass();
        $user->role = 'reader';
        $view = $server->connect()->withIdentity($user);
        $user->role = 'admin';
        $view->get('a');
        self::assertSame(['identity' => ['role' => 'reader']], $server->drain()[0][3]);
    }

    public function testTheClientAndOtherViewsAreUnaffected(): void
    {
        $server = FakeServer::create();
        $client = $server->connect();
        $ada = $client->withIdentity('ada');
        $bob = $client->withIdentity('bob');
        foreach ([$ada, $client, $bob, $ada] as $one) {
            $one->get('a');
        }
        self::assertSame([
            ['get', 'a', null, ['identity' => 'ada']],
            ['get', 'a'],
            ['get', 'a', null, ['identity' => 'bob']],
            ['get', 'a', null, ['identity' => 'ada']],
        ], $server->drain());

        unset($ada, $bob);
        self::assertFalse($client->isClosed());
    }

    public function testWhatAViewDoesNotHave(): void
    {
        foreach ([IdentifiedClient::class, IdentifiedClusterClient::class] as $view) {
            foreach (['auth', 'close', '__destruct', 'withIdentity', '__call'] as $name) {
                self::assertFalse(method_exists($view, $name), "{$view}::{$name}");
            }
            self::assertSame(0, (new \ReflectionMethod($view, 'hello'))->getNumberOfParameters());
            self::assertFalse(is_a($view, Client::class, true));
        }
        foreach (['watch', 'subscribe', 'sendNoReply', 'preparePath'] as $name) {
            self::assertFalse(method_exists(IdentifiedClusterClient::class, $name), $name);
        }
    }

    public function testAClusterClientKeepsItInAllAttemptsAndGroups(): void
    {
        $this->cluster = FakeCluster::start(2);
        $view = $this->cluster->connect()->withIdentity(self::ADA);

        $this->cluster->failWith('TRYAGAIN', 'hang up');
        $view->set('a', 1);
        $requests = array_merge(...$this->cluster->drain());
        self::assertCount(3, $requests);
        self::assertCount(1, array_unique(array_map(static fn (array $request): string => Cbor::encode($request[3]), $requests)));
        self::assertSame(self::ADA, $requests[0][3]['identity']);
        self::assertArrayHasKey('write_id', $requests[0][3]);

        $this->cluster->failWith('TRYAGAIN', 'hang up');
        $view->get('a');
        $requests = array_merge(...$this->cluster->drain());
        self::assertSame(array_fill(0, 3, ['get', 'a', null, ['identity' => self::ADA]]), $requests);

        $this->cluster->failWith('hang up');
        $view->pipeline(array_map(
            static fn (int $i): Request => $i % 2 === 0 ? new Request('set', "k{$i}", 1) : new Request('exists', "k{$i}"),
            range(0, 19),
        ));
        foreach ($this->cluster->drain() as $group) {
            self::assertNotSame([], $group);
            foreach ($group as $request) {
                self::assertSame(self::ADA, $request[3]['identity']);
            }
        }
    }
}
