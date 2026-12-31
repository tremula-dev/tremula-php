<?php

declare(strict_types=1);

namespace Tremula\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tremula\Bytes;
use Tremula\Exception\ClientException;
use Tremula\Request;
use Tremula\Tests\Fixtures\CartItem;

final class ObjectsTest extends TestCase
{
    public function testCallMethodAndGateCheck(): void
    {
        $server = FakeServer::create();
        $client = $server->connect();

        $client->callMethod('sales.shoes.reserve');
        $client->callMethod('sales.shoes.reserve', ['quantity' => 2], 'replicated');
        $client->callMethod('sales.shoes.reserve', new CartItem('A1', 1, 2.5));
        $client->gateCheck();
        $client->gateCheck('orders', examples: 3);
        self::assertSame([
            ['call', 'sales.shoes.reserve'],
            ['call', 'sales.shoes.reserve', ['quantity' => 2], ['consistency' => 'replicated']],
            ['call', 'sales.shoes.reserve', ['sku' => 'A1', 'qty' => 1, 'unit_price' => 2.5]],
            ['gate.check', '.', null, ['examples' => 20]],
            ['gate.check', 'orders', null, ['examples' => 3]],
        ], $server->drain());
    }

    public function testPlugins(): void
    {
        $server = FakeServer::create();
        $client = $server->connect();

        self::assertSame('d1', $client->pluginPut('text'));
        self::assertSame('d1', $client->pluginPut(new Bytes("\xff")));
        self::assertEquals([['plugin.put', null, new Bytes('text')], ['plugin.put', null, new Bytes("\xff")]], $server->drain());

        $client->pluginAttach('orders.*', 'order');
        $client->pluginAttach('orders.*', 'order', 'c', 's', report: true, instructions: 5, isolated: false, force: true);
        $client->pluginAttach('orders.*', 'order', report: false);
        $client->pluginRollBack('orders.*', 'order');
        $client->pluginRollBack('orders.*', 'order', force: true);
        $client->pluginDetach('orders.*', 'order');
        $client->pluginList();
        self::assertSame(['d2'], $client->pluginPrune());
        $names = ['pattern' => 'orders.*', 'name' => 'order'];
        self::assertSame([
            ['plugin.attach', null, null, $names],
            ['plugin.attach', null, null, $names + [
                'component' => 'c', 'settings' => 's', 'mode' => 'report', 'instructions' => 5, 'isolated' => false, 'force' => true,
            ]],
            ['plugin.attach', null, null, $names + ['mode' => 'enforce']],
            ['plugin.attach', null, null, $names + ['former' => true]],
            ['plugin.attach', null, null, $names + ['former' => true, 'force' => true]],
            ['plugin.detach', null, null, $names],
            ['plugin.list'],
            ['plugin.prune'],
        ], $server->drain());
    }

    public function testAClusterClientSendsCallsToThePrimaryWithAWriteId(): void
    {
        $cluster = FakeCluster::start(3);
        try {
            $client = $cluster->connect();
            $cluster->failWith('TRYAGAIN');
            for ($i = 0; $i < 10; $i++) {
                $path = "sales{$i}.shoes.reserve";
                $client->callMethod($path);
                $seen = array_filter($cluster->drain());
                self::assertSame([$client->getRouter()->route($path) % 3], array_keys($seen));
                $requests = reset($seen);
                self::assertCount($i === 0 ? 2 : 1, $requests);
                self::assertSame($requests[0], end($requests));
                self::assertIsArray($requests[0][3]['write_id']);
            }
        } finally {
            $cluster->stop();
        }
    }

    /**
     * @return list<array{string}>
     */
    public static function errorCodes(): array
    {
        return [
            ['REFUSED'], ['DENIED'], ['NOGATE'], ['GATEFAILED'], ['GATELIMIT'], ['BADPLUGIN'], ['INVALIDDATA'], ['NOTREADY'],
            ['SWITCHING'], ['NOSTORE'], ['LATER'],
        ];
    }

    #[DataProvider('errorCodes')]
    public function testErrorsHaveTheirCodeAndMessage(string $code): void
    {
        $client = FakeServer::create(static fn (Request $request): ClientException => new ClientException($code, 'because'))->connect();
        try {
            $client->callMethod('a.b');
            self::fail('Expected ClientException');
        } catch (ClientException $e) {
            self::assertSame([$code, 'because', "{$code} because"], [$e->getErrorCode(), $e->getDetail(), $e->getMessage()]);
        }
    }
}
