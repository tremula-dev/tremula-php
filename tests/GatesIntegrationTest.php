<?php

declare(strict_types=1);

namespace Tremula\Tests;

use PHPUnit\Framework\TestCase;
use Tremula\Bytes;
use Tremula\Client;
use Tremula\ClusterClient;
use Tremula\Exception\ClientException;
use Tremula\Request;

/**
 * With gates that decide about access, and components that are attached while the cluster is in use.
 */
final class GatesIntegrationTest extends TestCase
{
    // Both are from spec/objects of the server. The settings of the first are the name of what it does.
    private const GATEKEEPER = __DIR__ . '/Fixtures/gatekeeper.wasm';
    private const PROBE = __DIR__ . '/Fixtures/probe.wasm';

    private ?string $dir = null;
    /** @var list<array{proc: resource, pipes: array<int, resource>, port: int}> */
    private array $nodes = [];

    protected function tearDown(): void
    {
        foreach ($this->nodes as $node) {
            ServerHarness::stopProcess($node);
        }
        if ($this->dir !== null) {
            ServerHarness::removeDir($this->dir);
        }
    }

    /**
     * @return list<int> The ports
     */
    private function startNodes(int $count): array
    {
        $bin = ServerHarness::binaryPath();
        if ($bin === null) {
            self::markTestSkipped('TREMULA_BIN not found; skipping live tests of gates');
        }
        $this->dir = $dir = ServerHarness::makeTempDir('tremula_gates_php_');
        $args = [
            "--store=file://{$dir}/store", '--no-journal', '--allow-unauthenticated',
            '--shard-depth=orders=2', '--shard-depth=items=2', '--object-class=probe.*=' . self::PROBE,
        ];
        foreach (['orders.*' => 'rules', 'items.*' => 'public'] as $pattern => $mode) {
            file_put_contents("{$dir}/{$mode}", $mode);
            $args[] = "--object-class={$pattern}=" . self::GATEKEEPER . ",settings={$dir}/{$mode}";
        }
        for ($i = 0; $i < $count; $i++) {
            $this->nodes[] = ServerHarness::startServer($bin, ServerHarness::findFreePort(), [...$args, "--node-name=node{$i}"]);
        }
        $ports = array_column($this->nodes, 'port');
        self::waitUntil(static function () use ($ports, $count): bool {
            foreach ($ports as $port) {
                $topology = (new Client('127.0.0.1', $port))->clusterTopology();
                if (count($topology['nodes']) !== $count || in_array(null, array_column($topology['slots'], 'primary'), true)) {
                    return false;
                }
            }

            return true;
        });

        return $ports;
    }

    private static function waitUntil(callable $condition): void
    {
        $deadline = microtime(true) + 20.0;
        while (!$condition()) {
            self::assertLessThan($deadline, microtime(true), 'Timed out');
            usleep(20_000);
        }
    }

    private static function assertCode(string $code, callable $fn): string
    {
        try {
            $fn();
        } catch (ClientException $e) {
            self::assertSame($code, $e->getErrorCode(), $e->getMessage());

            return $e->getDetail();
        }
        self::fail("Expected {$code}");
    }

    private function checkAccess(Client|ClusterClient $app): void
    {
        $ann = $app->withIdentity('ann');
        $bob = $app->withIdentity('bob');
        $orders = array_map(static fn (int $i): string => "orders.o{$i}", range(0, 7));
        foreach ($orders as $order) {
            $app->set($order, ['state' => 'new', 'owner' => 'ann', 'secret' => 7]);
            foreach ([$app, $ann] as $allowed) {
                self::assertSame(7, $allowed->get("{$order}.secret"));
                self::assertTrue($allowed->set("{$order}.note", 'x'));
                self::assertSame([7], $allowed->batch([new Request('get', "{$order}.secret")])['results']);
                self::assertSame([7, true], $allowed->pipeline([new Request('get', "{$order}.secret"), new Request('exists', $order)]));
            }
            self::assertStringContainsString('not-yours', self::assertCode('DENIED', fn () => $bob->get("{$order}.secret")));
            self::assertCode('DENIED', fn () => $bob->get("{$order}.secret", 'primary'));
            self::assertCode('DENIED', fn () => $bob->set("{$order}.note", 'y'));
            self::assertCode('DENIED', fn () => $bob->batch([new Request('set', "{$order}.note", 'y')]));
            self::assertCode('DENIED', fn () => $bob->call('get', $order, null, ['identity' => 'ann']));
            self::assertSame('x', $bob->get("{$order}.note"));
        }
        self::assertCode('DENIED', fn () => $bob->pipeline(array_map(static fn (string $o): Request => new Request('set', "{$o}.note", 'y'), $orders)));
        self::assertSame(array_fill(0, 8, 'x'), $app->pipeline(array_map(static fn (string $o): Request => new Request('get', "{$o}.note"), $orders)));
        self::assertCode('REFUSED', fn () => $app->set('orders.o1.state', 'sent'));
        self::assertCode('NOPERM', fn () => $ann->flush());
        self::assertCode('NOPERM', fn () => $ann->pluginList());
    }

    private function checkMethods(Client|ClusterClient $app): void
    {
        for ($i = 0; $i < 4; $i++) {
            $probe = "probe.p{$i}";
            self::assertSame(1, $app->callMethod("{$probe}.incr"));
            self::assertSame(2, $app->callMethod("{$probe}.incr", [], 'replicated'));
            self::assertSame(2, $app->get("{$probe}.number"));
            self::assertSame(['a' => 1], $app->callMethod("{$probe}.echo", ['a' => 1]));
            self::assertNull($app->callMethod("{$probe}.who"));
            foreach ([['user' => 17], false, new Bytes("\x00")] as $identity) {
                self::assertEquals($identity, $app->withIdentity($identity)->callMethod("{$probe}.who"));
            }
        }
        self::assertStringContainsString('no-method', self::assertCode('REFUSED', fn () => $app->callMethod('probe.p1.fly')));
    }

    private function checkPlugins(Client|ClusterClient $app): void
    {
        $gate = $app->pluginPut((string) file_get_contents(self::GATEKEEPER));
        $settings = $app->pluginPut('name');
        $app->set('users.u1', ['x' => 1]);

        $app->pluginAttach('users.*', 'names', $gate, $settings, report: true);
        $app->set('users.u2', ['x' => 1]);
        $checked = $app->gateCheck('users', examples: 1);
        self::assertSame([2, 2, 1], [$checked['checked'], $checked['refused'], count($checked['problems'])]);
        self::assertSame(1, $app->gateCheck('users.u1')['refused']);

        self::assertCode('INVALIDDATA', fn () => $app->pluginAttach('users.*', 'names', report: false));
        $app->pluginAttach('users.*', 'names', report: false, instructions: 5_000_000, force: true);
        self::assertCode('REFUSED', fn () => $app->set('users.u3', ['x' => 1]));
        $plugin = array_column($app->pluginList()['plugins'], null, 'name')['names'];
        self::assertSame(
            ['enforce', 5_000_000, $gate, $settings],
            [$plugin['mode'], $plugin['instructions'], $plugin['component'], $plugin['settings']],
        );

        $app->pluginRollBack('users.*', 'names');
        self::assertTrue($app->set('users.u3', ['x' => 1]));
        self::assertCode('INVALIDDATA', fn () => $app->pluginRollBack('users.*', 'names'));
        $app->pluginRollBack('users.*', 'names', force: true);
        self::assertCode('REFUSED', fn () => $app->set('users.u4', ['x' => 1]));

        self::assertTrue($app->pluginDetach('users.*', 'names')['changed']);
        self::assertTrue($app->set('users.u4', ['x' => 1]));
        self::assertCode('BADPLUGIN', fn () => $app->pluginRollBack('users.*', 'names'));
        // The gatekeeper is also attached elsewhere.
        self::assertSame([$settings], $app->pluginPrune());
        self::assertSame([], $app->pluginPrune());
    }

    private function checkSubscriptions(Client $app): void
    {
        $bob = $app->withIdentity('bob');
        $app->set('items.open', ['public' => true, 'n' => 0]);
        $app->set('items.closed', ['public' => false, 'n' => 0]);
        self::assertCode('DENIED', fn () => $bob->watch('items.closed'));
        self::assertCode('DENIED', fn () => $bob->liveQuery('items.closed.n'));

        $seen = $bob->watch('items');
        $query = $bob->liveQuery('items.open.n');
        self::assertSame(0, $query->receive(5.0)['value']);
        $app->set('items.closed.n', 1);
        $app->set('items.open.n', 2);
        self::assertSame('items.open.n', $seen->receive(5.0)['path']);
        self::assertSame(2, $query->receive(5.0)['value']);
        self::assertTrue($bob->unsubscribe($seen));

        self::assertSame(2, $bob->get($bob->preparePath('items.open.n')));
        self::assertCode('DENIED', fn () => $bob->get($bob->preparePath('items.closed.n')));
        $bob->sendNoReply('set', 'orders.quiet', ['state' => 'new', 'owner' => 'ann']);
        self::waitUntil(fn () => $app->exists('orders.quiet'));
        $bob->sendNoReply('set', 'orders.quiet.note', 'y');
        $app->withIdentity('ann')->sendNoReply('set', 'orders.quiet.done', true);
        self::waitUntil(fn () => $app->exists('orders.quiet.done'));
        self::assertFalse($app->exists('orders.quiet.note'));
    }

    public function testAClientOfASingleNode(): void
    {
        $app = new Client('127.0.0.1', $this->startNodes(1)[0]);
        $this->checkAccess($app);
        $this->checkMethods($app);
        $this->checkPlugins($app);
        $this->checkSubscriptions($app);
    }

    public function testAClusterClientAndAClientOfOneOfTheNodes(): void
    {
        $ports = $this->startNodes(3);
        $app = new ClusterClient(array_map(static fn (int $port): array => ['127.0.0.1', $port], $ports), writeTimeout: 15.0);
        $this->checkAccess($app);
        $this->checkMethods($app);
        $this->checkPlugins($app);
        $this->checkSubscriptions(new Client('127.0.0.1', $ports[1]));
    }
}
