<?php

declare(strict_types=1);

namespace Tremula\Tests;

use Tremula\Client;

final class ServerHarness
{
    public const DEFAULT_BIN = '/Users/stephenbelanger/Code/crystal/tremula/tremula/bin/tremula';

    public static function binaryPath(): ?string
    {
        $env = getenv('TREMULA_BIN');
        $path = ($env !== false && $env !== '') ? $env : self::DEFAULT_BIN;

        return (is_file($path) && is_executable($path)) ? $path : null;
    }

    public static function findFreePort(): int
    {
        $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if ($server === false) {
            throw new \RuntimeException("Unable to allocate free port: [{$errno}] {$errstr}");
        }
        $name = stream_socket_get_name($server, false);
        fclose($server);
        if ($name === false) {
            throw new \RuntimeException('Unable to read bound socket address');
        }
        $pos = strrpos($name, ':');
        if ($pos === false) {
            throw new \RuntimeException("Unexpected socket address: {$name}");
        }

        return (int) substr($name, $pos + 1);
    }

    public static function makeTempDir(string $prefix = 'tremula_php_'): string
    {
        $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . $prefix . bin2hex(random_bytes(6));
        if (!mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new \RuntimeException("Failed to create temp dir: {$dir}");
        }

        return $dir;
    }

    public static function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($items as $item) {
            if ($item->isDir()) {
                @rmdir($item->getPathname());
            } else {
                @unlink($item->getPathname());
            }
        }
        @rmdir($dir);
    }

    /**
     * @param list<string> $args
     * @return array{proc: resource, pipes: array<int, resource>, port: int}
     */
    public static function startServer(
        string $bin,
        int $port,
        array $args,
        ?string $authToken = null,
        float $readyTimeoutSeconds = 10.0,
    ): array {
        $cmd = array_merge([$bin, "--port={$port}"], $args);
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $proc = proc_open($cmd, $descriptors, $pipes);
        if (!is_resource($proc)) {
            throw new \RuntimeException('Failed to spawn tremula process');
        }
        fclose($pipes[0]);
        unset($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $handle = ['proc' => $proc, 'pipes' => $pipes, 'port' => $port];

        try {
            self::waitReady($handle, $port, $authToken, $readyTimeoutSeconds);
        } catch (\Throwable $e) {
            self::stopProcess($handle);
            throw $e;
        }

        return $handle;
    }

    /**
     * @param array{proc: resource, pipes: array<int, resource>, port: int} $handle
     */
    public static function stopProcess(array $handle): void
    {
        $proc = $handle['proc'];
        if (!is_resource($proc)) {
            return;
        }

        $status = proc_get_status($proc);
        if ($status['running']) {
            @proc_terminate($proc, 15);
            $deadline = microtime(true) + 3.0;
            while (microtime(true) < $deadline) {
                $status = proc_get_status($proc);
                if (!$status['running']) {
                    break;
                }
                usleep(20_000);
            }
            if ($status['running']) {
                @proc_terminate($proc, 9);
                usleep(50_000);
            }
        }

        foreach ($handle['pipes'] as $pipe) {
            if (is_resource($pipe)) {
                @fclose($pipe);
            }
        }
        @proc_close($proc);
    }

    /**
     * @param array{proc: resource, pipes: array<int, resource>, port: int} $handle
     */
    public static function killProcess(array $handle): void
    {
        $proc = $handle['proc'];
        if (!is_resource($proc)) {
            return;
        }

        $status = proc_get_status($proc);
        if ($status['running']) {
            @proc_terminate($proc, 9);
            $deadline = microtime(true) + 2.0;
            while (microtime(true) < $deadline) {
                $status = proc_get_status($proc);
                if (!$status['running']) {
                    break;
                }
                usleep(10_000);
            }
        }

        foreach ($handle['pipes'] as $pipe) {
            if (is_resource($pipe)) {
                @fclose($pipe);
            }
        }
        @proc_close($proc);
    }

    /**
     * @param array{proc: resource, pipes: array<int, resource>, port: int} $handle
     */
    private static function waitReady(array $handle, int $port, ?string $authToken, float $timeoutSeconds): void
    {
        $deadline = microtime(true) + $timeoutSeconds;
        $lastErr = '';

        while (microtime(true) < $deadline) {
            $status = proc_get_status($handle['proc']);
            if (!$status['running']) {
                $stdout = stream_get_contents($handle['pipes'][1]) ?: '';
                $stderr = stream_get_contents($handle['pipes'][2]) ?: '';
                throw new \RuntimeException(
                    "tremula exited prematurely (code {$status['exitcode']}): stdout={$stdout} stderr={$stderr}"
                );
            }

            try {
                $client = new Client('127.0.0.1', $port, token: $authToken, connectTimeout: 0.5);
                $pong = $client->ping();
                $client->close();
                if ($pong === 'pong') {
                    return;
                }
            } catch (\Throwable $e) {
                $lastErr = $e->getMessage();
            }

            usleep(30_000);
        }

        $stderr = stream_get_contents($handle['pipes'][2]) ?: '';
        throw new \RuntimeException("Timed out waiting for tremula on port {$port}: {$lastErr} stderr={$stderr}");
    }
}
