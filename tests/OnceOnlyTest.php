<?php

declare(strict_types=1);

namespace Tremula\Tests;

use PHPUnit\Framework\TestCase;
use Tremula\ClusterClient;
use Tremula\Exception\ClientException;
use Tremula\Exception\TremulaException;
use Tremula\Request;

/**
 * Going back to the former version of a plugin twice undoes it, so this must not be repeated if it may have happened.
 */
final class OnceOnlyTest extends TestCase
{
    private const FORMER = ['pattern' => 'a.*', 'name' => 'a', 'former' => true];

    private FakeCluster $cluster;
    private ClusterClient $client;

    protected function setUp(): void
    {
        // There is only one node, so that all requests are in one group.
        $this->cluster = FakeCluster::start(1);
        $this->client = $this->cluster->connect();
    }

    protected function tearDown(): void
    {
        $this->client->close();
        $this->cluster->stop();
    }

    private static function rollBack(): Request
    {
        return new Request('plugin.attach', null, null, self::FORMER);
    }

    /**
     * @return list<string>
     */
    private function sent(): array
    {
        return array_column($this->cluster->drain()[0], 0);
    }

    public function testItIsSentOnceIfThatFails(): void
    {
        $ways = [
            fn () => $this->client->pluginRollBack('a.*', 'a'),
            fn () => $this->client->withIdentity('ada')->pluginRollBack('a.*', 'a'),
            fn () => $this->client->call(self::rollBack()),
            fn () => $this->client->pipeline([self::rollBack()]),
        ];
        foreach (['TRYAGAIN', 'hang up'] as $failure) {
            foreach ($ways as $way) {
                $this->cluster->failWith($failure);
                try {
                    $way();
                    self::fail('Expected an exception');
                } catch (TremulaException $e) {
                    self::assertSame($failure === 'TRYAGAIN', $e instanceof ClientException);
                }
                self::assertSame(['plugin.attach'], $this->sent());
            }
        }
    }

    public function testOtherChangesOfPluginsAreRepeated(): void
    {
        foreach ([[], ['former' => false]] as $opts) {
            $this->cluster->failWith('TRYAGAIN', 'hang up');
            $this->client->call('plugin.attach', null, null, ['pattern' => 'a.*', 'name' => 'a'] + $opts);
            self::assertCount(3, $this->sent());
        }
    }

    public function testItIsRepeatedIfItWasNotSent(): void
    {
        $nodes = new \ReflectionProperty(ClusterClient::class, 'nodes');
        $peers = new \ReflectionProperty(ClusterClient::class, 'peers');
        foreach ([fn () => $this->client->call(self::rollBack()), fn () => $this->client->pipeline([self::rollBack()])[0]] as $way) {
            // Nobody listens there. The next topology has the right port.
            $broken = $nodes->getValue($this->client);
            $broken['n0']['port'] = ServerHarness::findFreePort();
            $nodes->setValue($this->client, $broken);
            $peers->setValue($this->client, []);
            self::assertSame(FakeServer::ANSWER, $way());
            self::assertSame(['plugin.attach'], $this->sent());
        }
    }

    public function testAPipelineRepeatsNoChangeOfPlugins(): void
    {
        $names = ['pattern' => 'a.*', 'name' => 'a'];
        $attach = new Request('plugin.attach', null, null, $names);
        $set = new Request('set', 'a', 1);
        $this->cluster->failWith('plugin.attach: TRYAGAIN', 'set: TRYAGAIN');
        try {
            $this->client->pipeline([
                $attach, self::rollBack(), new Request('plugin.detach', null, null, $names), new Request('plugin.prune'), $set,
            ]);
            self::fail('Expected ClientException');
        } catch (ClientException $e) {
            self::assertSame('TRYAGAIN', $e->getErrorCode());
        }
        self::assertSame(['plugin.attach', 'plugin.attach', 'plugin.detach', 'plugin.prune', 'set', 'set'], $this->sent());

        // Nobody knows what has become of the attach.
        $this->cluster->failWith('plugin.attach: hang up');
        try {
            $this->client->pipeline([$attach, $set]);
            self::fail('Expected an exception');
        } catch (TremulaException $e) {
            self::assertNotInstanceOf(ClientException::class, $e);
        }
        self::assertSame(['plugin.attach', 'set'], $this->sent());
    }

    public function testChangesOfPluginsStayInOrder(): void
    {
        $cluster = FakeCluster::start(3);
        try {
            $client = $cluster->connect();
            for ($i = 0; $i < 10; $i++) {
                $client->pipeline([new Request('plugin.attach'), self::rollBack(), new Request('plugin.prune')]);
                self::assertCount(1, array_filter($cluster->drain()));
            }
        } finally {
            $cluster->stop();
        }
    }

    public function testItIsNotRepeatedBecauseOfOthersInAPipeline(): void
    {
        $set = new Request('set', 'a', 1);
        foreach ([[$set, self::rollBack()], [self::rollBack(), $set]] as $requests) {
            $this->cluster->failWith('set: TRYAGAIN');
            self::assertSame([FakeServer::ANSWER, FakeServer::ANSWER], $this->client->pipeline($requests));
            self::assertEqualsCanonicalizing(['plugin.attach', 'set', 'set'], $this->sent());
        }
    }

    public function testItsOwnErrorIsThrownAndOthersAreStillRepeated(): void
    {
        foreach ([['set: TRYAGAIN', 'plugin.attach: TRYAGAIN'], ['plugin.attach: TRYAGAIN']] as $failures) {
            $this->cluster->failWith(...$failures);
            try {
                $this->client->pipeline([new Request('set', 'a', 1), self::rollBack()]);
                self::fail('Expected ClientException');
            } catch (ClientException $e) {
                self::assertSame('TRYAGAIN', $e->getErrorCode());
            }
            $sent = [...array_fill(0, count($failures), 'set'), 'plugin.attach'];
            self::assertEqualsCanonicalizing($sent, $this->sent());
        }
    }

    public function testAnAnswerCountsEvenIfTheConnectionIsLostAfterwards(): void
    {
        $this->cluster->failWith('set: hang up');
        self::assertSame(
            [FakeServer::ANSWER, FakeServer::ANSWER],
            $this->client->pipeline([self::rollBack(), new Request('set', 'a', 1)]),
        );
        self::assertSame(['plugin.attach', 'set', 'set'], $this->sent());

        // Here nobody knows.
        $this->cluster->failWith('set: hang up');
        try {
            $this->client->pipeline([new Request('set', 'a', 1), self::rollBack()]);
            self::fail('Expected an exception');
        } catch (TremulaException $e) {
            self::assertNotInstanceOf(ClientException::class, $e);
        }
        self::assertSame(['set', 'set'], $this->sent());
    }
}
