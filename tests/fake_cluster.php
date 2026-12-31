<?php

declare(strict_types=1);

/*
 * The nodes of a cluster that answer all requests, for FakeCluster. The slots take turns among them. Prints the ports.
 *
 * With `test.fail`, the next requests fail in the ways of its value: with an error code, `hang up`, or
 * `delay`. `test.seen`
 * returns the requests since the last time, for each node, except those for the topology without options.
 */

namespace Tremula\Tests;

use Tremula\Cbor;
use Tremula\Frame;
use Tremula\Request;

require __DIR__ . '/../vendor/autoload.php';

const SLOTS = 8;

$listeners = $ports = $seen = [];
for ($i = 0; $i < (int) $argv[1]; $i++) {
    $listeners[$i] = stream_socket_server('tcp://127.0.0.1:0');
    $ports[$i] = (int) substr(strrchr(stream_socket_get_name($listeners[$i], false), ':'), 1);
    $seen[$i] = [];
}
$topology = ['epoch' => 1, 'slot_count' => SLOTS, 'default_depth' => 1, 'rules' => new \stdClass()];
foreach ($ports as $i => $port) {
    $topology['nodes']["n{$i}"] = ['host' => '127.0.0.1', 'port' => $port];
}
for ($slot = 0; $slot < SLOTS; $slot++) {
    $id = 'n' . $slot % count($ports);
    $topology['slots'][] = ['primary' => $id, 'in_sync' => [$id]];
}
echo implode(' ', $ports), "\n";

$failures = $sockets = $nodes = $buffers = [];
// Ends with the test, even if that crashes.
while (!feof(STDIN)) {
    $read = [STDIN, ...$listeners, ...$sockets];
    $write = $except = null;
    stream_select($read, $write, $except, null);
    foreach ($read as $socket) {
        if ($socket === STDIN) {
            fread(STDIN, 1);
            continue;
        }
        $node = array_search($socket, $listeners, true);
        if ($node !== false) {
            $new = stream_socket_accept($socket);
            $sockets[(int) $new] = $new;
            $nodes[(int) $new] = $node;
            $buffers[(int) $new] = '';
            continue;
        }
        $key = (int) $socket;
        $data = fread($socket, 65536);
        $open = $data !== '' && $data !== false;
        $buffers[$key] .= (string) $data;
        while ($open && strlen($buffers[$key]) >= Frame::HEADER_SIZE) {
            $size = Frame::HEADER_SIZE + unpack('N', $buffers[$key], 4)[1];
            if (strlen($buffers[$key]) < $size) {
                break;
            }
            $frame = Frame::decode(substr($buffers[$key], 0, $size));
            $buffers[$key] = substr($buffers[$key], $size);
            $request = new Request(...$frame->decodeValue());
            $type = Frame::TYPE_RESPONSE;
            if ($request->op === 'test.fail') {
                $failures = $request->value;
                $answer = true;
            } elseif ($request->op === 'test.seen') {
                $answer = $seen;
                $seen = array_fill(0, count($ports), []);
            } elseif ($request->op === 'cluster.topology' && $request->opts === null) {
                $answer = $topology;
            } else {
                $seen[$nodes[$key]][] = $request->toArray();
                $answer = $request->op === 'cluster.topology' ? $topology : FakeServer::ANSWER;
                // "op: failure" waits for that operation.
                [$op, $failure] = array_pad(explode(': ', $failures[0] ?? ''), -2, $request->op);
                if ($op === $request->op) {
                    array_shift($failures);
                } else {
                    $failure = '';
                }
                if ($failure === 'hang up') {
                    $open = false;
                    break;
                }
                if ($failure === 'delay') {
                    usleep(1_500_000);
                } elseif ($failure !== '') {
                    $type = Frame::TYPE_ERROR;
                    $answer = ['code' => $failure, 'message' => 'on purpose'];
                }
            }
            fwrite($socket, (new Frame($type, $frame->id, Cbor::encode($answer)))->encode());
        }
        if (!$open) {
            fclose($socket);
            unset($sockets[$key], $nodes[$key], $buffers[$key]);
        }
    }
}
