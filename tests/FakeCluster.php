<?php

declare(strict_types=1);

namespace Tremula\Tests;

use Tremula\Client;
use Tremula\ClusterClient;

/**
 * Nodes that answer all requests, in another process. See fake_cluster.php.
 */
final class FakeCluster
{
    /** @var list<int> */
    private array $ports;
    private Client $control;

    /**
     * @param resource $proc
     * @param array<int, resource> $pipes
     */
    private function __construct(
        private $proc,
        private array $pipes,
    ) {
        $this->ports = array_map(intval(...), explode(' ', trim((string) fgets($pipes[1]))));
        $this->control = new Client('127.0.0.1', $this->ports[0]);
    }

    public static function start(int $size): self
    {
        $proc = proc_open([PHP_BINARY, __DIR__ . '/fake_cluster.php', (string) $size], [['pipe', 'r'], ['pipe', 'w'], STDERR], $pipes);
        if ($proc === false) {
            throw new \RuntimeException('Failed to spawn the fake cluster');
        }

        return new self($proc, $pipes);
    }

    public function connect(): ClusterClient
    {
        return new ClusterClient(array_map(static fn (int $port): array => ['127.0.0.1', $port], $this->ports));
    }

    public function failWith(string ...$failures): void
    {
        $this->control->call('test.fail', null, $failures);
    }

    /**
     * The requests since the last time, for each node.
     *
     * @return list<list<list<mixed>>>
     */
    public function drain(): array
    {
        return $this->control->call('test.seen');
    }

    public function stop(): void
    {
        $this->control->close();
        array_map(fclose(...), $this->pipes);
        proc_close($this->proc);
    }
}
