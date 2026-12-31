<?php

declare(strict_types=1);

namespace Tremula\Tests;

use PHPUnit\Framework\TestCase;
use Tremula\Bytes;
use Tremula\Cbor;
use Tremula\Exception\ClientException;
use Tremula\Exception\ProtocolException;
use Tremula\Exception\WrongTypeException;
use Tremula\Frame;
use Tremula\Request;
use Tremula\TremulaSet;

final class CborAndFrameTest extends TestCase
{
    public function testVector01RequestPing(): void
    {
        $hex = '1100000100000006816470696e67';
        $bin = hex2bin($hex);
        self::assertIsString($bin);

        $frame = Frame::request(new Request('ping'), 1);
        self::assertSame($hex, bin2hex($frame->encode()));

        $decoded = Frame::decode($bin);
        self::assertSame(Frame::TYPE_REQUEST, $decoded->type);
        self::assertSame(Frame::FLAG_NONE, $decoded->flags);
        self::assertSame(1, $decoded->id);
        self::assertSame(['ping'], $decoded->decodeValue());
    }

    public function testVector02ResponsePong(): void
    {
        $hex = '120000010000000564706f6e67';
        $bin = hex2bin($hex);
        self::assertIsString($bin);

        $frame = new Frame(Frame::TYPE_RESPONSE, 1, Cbor::encode('pong'));
        self::assertSame($hex, bin2hex($frame->encode()));

        $decoded = Frame::decode($bin);
        self::assertSame(Frame::TYPE_RESPONSE, $decoded->type);
        self::assertSame(1, $decoded->id);
        self::assertSame('pong', $decoded->decodeValue());
    }

    public function testVector03RequestGetSessionUser(): void
    {
        $hex = '110000020000001682636765747073657373696f6e732e73312e75736572';
        $bin = hex2bin($hex);
        self::assertIsString($bin);

        $frame = Frame::request(new Request('get', 'sessions.s1.user'), 2);
        self::assertSame($hex, bin2hex($frame->encode()));

        $decoded = Frame::decode($bin);
        self::assertSame(Frame::TYPE_REQUEST, $decoded->type);
        self::assertSame(2, $decoded->id);
        self::assertSame(['get', 'sessions.s1.user'], $decoded->decodeValue());
    }

    public function testVector04RequestSetWithTtl(): void
    {
        $hex = '110000030000001f84637365746d73657373696f6e732e73312e6e05a16674746c5f6d7319ea60';
        $bin = hex2bin($hex);
        self::assertIsString($bin);

        $frame = Frame::request(new Request('set', 'sessions.s1.n', 5, ['ttl_ms' => 60000]), 3);
        self::assertSame($hex, bin2hex($frame->encode()));

        $decoded = Frame::decode($bin);
        self::assertSame(Frame::TYPE_REQUEST, $decoded->type);
        self::assertSame(3, $decoded->id);
        self::assertSame(['set', 'sessions.s1.n', 5, ['ttl_ms' => 60000]], $decoded->decodeValue());
    }

    public function testVector05ResponseTrue(): void
    {
        $hex = '1200000300000001f5';
        $bin = hex2bin($hex);
        self::assertIsString($bin);

        $frame = new Frame(Frame::TYPE_RESPONSE, 3, Cbor::encode(true));
        self::assertSame($hex, bin2hex($frame->encode()));

        $decoded = Frame::decode($bin);
        self::assertSame(Frame::TYPE_RESPONSE, $decoded->type);
        self::assertSame(3, $decoded->id);
        self::assertTrue($decoded->decodeValue());
    }

    public function testVector06RequestExpireWithNullValue(): void
    {
        $hex = '110000040000001684666578706972656161f6a16674746c5f6d731903e8';
        $bin = hex2bin($hex);
        self::assertIsString($bin);

        $frame = Frame::request(new Request('expire', 'a', null, ['ttl_ms' => 1000]), 4);
        self::assertSame($hex, bin2hex($frame->encode()));

        $decoded = Frame::decode($bin);
        self::assertSame(Frame::TYPE_REQUEST, $decoded->type);
        self::assertSame(4, $decoded->id);
        self::assertSame(['expire', 'a', null, ['ttl_ms' => 1000]], $decoded->decodeValue());
    }

    public function testVector07RequestNoReplyIncr(): void
    {
        $hex = '110100000000000b8264696e63726468697473';
        $bin = hex2bin($hex);
        self::assertIsString($bin);

        $frame = Frame::request(new Request('incr', 'hits'), Frame::CONNECTION_ID, Frame::FLAG_NO_REPLY);
        self::assertSame($hex, bin2hex($frame->encode()));

        $decoded = Frame::decode($bin);
        self::assertSame(Frame::TYPE_REQUEST, $decoded->type);
        self::assertSame(Frame::FLAG_NO_REPLY, $decoded->flags);
        self::assertSame(0, $decoded->id);
        self::assertSame(['incr', 'hits'], $decoded->decodeValue());
    }

    public function testVector08ErrorWrongType(): void
    {
        $hex = '1300000500000023a264636f64656957524f4e4754595045676d6573736167656a6e6f742061206c697374';
        $bin = hex2bin($hex);
        self::assertIsString($bin);

        $frame = new Frame(Frame::TYPE_ERROR, 5, Cbor::encode(['code' => 'WRONGTYPE', 'message' => 'not a list']));
        self::assertSame($hex, bin2hex($frame->encode()));

        $decoded = Frame::decode($bin);
        self::assertSame(Frame::TYPE_ERROR, $decoded->type);
        self::assertSame(5, $decoded->id);

        $err = $decoded->decodeError();
        self::assertInstanceOf(WrongTypeException::class, $err);
        self::assertInstanceOf(ClientException::class, $err);
        self::assertSame('WRONGTYPE', $err->getErrorCode());
        self::assertSame('not a list', $err->getDetail());
    }

    public function testVector09RequestWatch(): void
    {
        $hex = '1100000600000009826577617463686161';
        $bin = hex2bin($hex);
        self::assertIsString($bin);

        $frame = Frame::request(new Request('watch', 'a'), 6);
        self::assertSame($hex, bin2hex($frame->encode()));

        $decoded = Frame::decode($bin);
        self::assertSame(['watch', 'a'], $decoded->decodeValue());
    }

    public function testVector10ResponseWatchAck(): void
    {
        $hex = '1200000600000008a164706174686161';
        $bin = hex2bin($hex);
        self::assertIsString($bin);

        $frame = new Frame(Frame::TYPE_RESPONSE, 6, Cbor::encode(['path' => 'a']));
        self::assertSame($hex, bin2hex($frame->encode()));

        $decoded = Frame::decode($bin);
        self::assertSame(['path' => 'a'], $decoded->decodeValue());
    }

    public function testVector11PushWatchChange(): void
    {
        $hex = '1400000600000030a5646b696e64657761746368656576656e74666368616e6765626f7063736574647061746863612e626576616c756501';
        $bin = hex2bin($hex);
        self::assertIsString($bin);

        $payload = [
            'kind' => 'watch',
            'event' => 'change',
            'op' => 'set',
            'path' => 'a.b',
            'value' => 1,
        ];
        $frame = new Frame(Frame::TYPE_PUSH, 6, Cbor::encode($payload));
        self::assertSame($hex, bin2hex($frame->encode()));

        $decoded = Frame::decode($bin);
        self::assertSame(Frame::TYPE_PUSH, $decoded->type);
        self::assertSame(Frame::FLAG_NONE, $decoded->flags);
        self::assertFalse($decoded->isEndOfStream());
        self::assertSame(6, $decoded->id);
        self::assertSame($payload, $decoded->decodeValue());
    }

    public function testVector12PushEndOfStreamLagged(): void
    {
        $hex = '140800060000002ea4646b696e64657761746368656576656e7466636c6f7365646470617468616166726561736f6e666c6167676564';
        $bin = hex2bin($hex);
        self::assertIsString($bin);

        $payload = [
            'kind' => 'watch',
            'event' => 'closed',
            'path' => 'a',
            'reason' => 'lagged',
        ];
        $frame = new Frame(Frame::TYPE_PUSH, 6, Cbor::encode($payload), Frame::FLAG_END_OF_STREAM);
        self::assertSame($hex, bin2hex($frame->encode()));

        $decoded = Frame::decode($bin);
        self::assertSame(Frame::TYPE_PUSH, $decoded->type);
        self::assertSame(Frame::FLAG_END_OF_STREAM, $decoded->flags);
        self::assertTrue($decoded->isEndOfStream());
        self::assertSame(6, $decoded->id);
        self::assertSame($payload, $decoded->decodeValue());
    }

    public function testVector13ResponseSetTag258(): void
    {
        $hex = '120000070000000fd90102826161fb3ff8000000000000';
        $bin = hex2bin($hex);
        self::assertIsString($bin);

        $set = new TremulaSet(['a', 1.5]);
        $frame = new Frame(Frame::TYPE_RESPONSE, 7, Cbor::encode($set));
        self::assertSame($hex, bin2hex($frame->encode()));

        $decoded = Frame::decode($bin);
        self::assertSame(Frame::TYPE_RESPONSE, $decoded->type);
        self::assertSame(7, $decoded->id);
        $val = $decoded->decodeValue();
        self::assertInstanceOf(TremulaSet::class, $val);
        self::assertCount(2, $val);
        self::assertTrue($val->contains('a'));
        self::assertTrue($val->contains(1.5));
        self::assertSame(['a', 1.5], $val->toArray());
    }

    public function testVector14ResponseTimeTag0(): void
    {
        $hex = '1200000800000021c0781e323032362d30312d30325430333a30343a30352e3030303030303030305a';
        $bin = hex2bin($hex);
        self::assertIsString($bin);

        $dt = new \DateTimeImmutable('2026-01-02T03:04:05Z', new \DateTimeZone('UTC'));
        $frame = new Frame(Frame::TYPE_RESPONSE, 8, Cbor::encode($dt));
        self::assertSame($hex, bin2hex($frame->encode()));

        $decoded = Frame::decode($bin);
        self::assertSame(Frame::TYPE_RESPONSE, $decoded->type);
        self::assertSame(8, $decoded->id);
        $val = $decoded->decodeValue();
        self::assertInstanceOf(\DateTimeImmutable::class, $val);
        self::assertSame('2026-01-02T03:04:05+00:00', $val->format(\DateTimeInterface::ATOM));
    }

    public function testCborEdgeCasesInt64FloatsBytesEpochUndefined(): void
    {
        // Int64 boundaries including PHP_INT_MIN and PHP_INT_MAX
        foreach ([0, 23, 24, 255, 256, 65535, 65536, 0xffffffff, 0x100000000, PHP_INT_MAX, -1, -24, -25, -256, -65536, -0x100000000, PHP_INT_MIN] as $n) {
            self::assertSame($n, Cbor::decode(Cbor::encode($n)));
        }

        // Undefined 0xf7 decodes as null
        self::assertNull(Cbor::decode("\xf7"));

        // Float16 (0xf9 0x3e00 = 1.5, 0xf9 0xbc00 = -1.0, 0xf9 0x0000 = 0.0, 0xf9 0x0001 = subnormal)
        self::assertSame(1.5, Cbor::decode("\xf9\x3e\x00"));
        self::assertSame(-1.0, Cbor::decode("\xf9\xbc\x00"));
        self::assertSame(0.0, Cbor::decode("\xf9\x00\x00"));
        self::assertEqualsWithDelta(5.960464477539063e-8, Cbor::decode("\xf9\x00\x01"), 1e-15);

        // Float32 (0xfa 0x3fc00000 = 1.5)
        self::assertSame(1.5, Cbor::decode("\xfa\x3f\xc0\x00\x00"));

        // Bytes distinct from UTF-8 text
        $bytes = new Bytes("\x00\xff\xfePH1234");
        $decodedBytes = Cbor::decode(Cbor::encode($bytes));
        self::assertInstanceOf(Bytes::class, $decodedBytes);
        self::assertTrue($bytes->equals($decodedBytes));

        // Tag 1 epoch seconds (int and float)
        $epochInt = Cbor::decode("\xc1" . Cbor::encode(1767323045));
        self::assertInstanceOf(\DateTimeImmutable::class, $epochInt);
        self::assertSame('2026-01-02T03:04:05+00:00', $epochInt->format(\DateTimeInterface::ATOM));

        $epochFloat = Cbor::decode("\xc1" . Cbor::encode(1767323045.25));
        self::assertInstanceOf(\DateTimeImmutable::class, $epochFloat);
        self::assertSame('2026-01-02T03:04:05.250000', $epochFloat->format('Y-m-d\TH:i:s.u'));
    }

    public function testCborRejectsInvalidInputs(): void
    {
        // Indefinite array
        $this->expectException(ProtocolException::class);
        Cbor::decode("\x9f\x01\xff");
    }

    public function testCborRejectsTrailingBytes(): void
    {
        $this->expectException(ProtocolException::class);
        Cbor::decode("\x01\x02");
    }

    public function testCborRejectsUnsupportedTag(): void
    {
        $this->expectException(ProtocolException::class);
        Cbor::decode("\xc2\x41\x01"); // Tag 2 bignum
    }

    public function testCborRejectsUnsignedGreaterThanInt64Max(): void
    {
        $this->expectException(ProtocolException::class);
        Cbor::decode("\x1b\x80\x00\x00\x00\x00\x00\x00\x00"); // 2^63
    }

    public function testCborRejectsNegativeLessThanInt64Min(): void
    {
        $this->expectException(ProtocolException::class);
        Cbor::decode("\x3b\x80\x00\x00\x00\x00\x00\x00\x00"); // -2^63 - 1
    }

    public function testFrameRejectsInvalidFlagsAndVersion(): void
    {
        // Invalid version 2
        try {
            Frame::decode("\x21\x00\x00\x01\x00\x00\x00\x01\xf6");
            self::fail('Expected ProtocolException');
        } catch (ProtocolException) {
            $this->addToAssertionCount(1);
        }

        // Invalid flag on Response frame
        try {
            Frame::decode("\x12\x01\x00\x01\x00\x00\x00\x01\xf6");
            self::fail('Expected ProtocolException');
        } catch (ProtocolException) {
            $this->addToAssertionCount(1);
        }
    }

    public function testClientDemuxesOutOfOrderPipelineAndInterleavedPushFrames(): void
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        self::assertIsArray($pair);
        [$clientSock, $serverSock] = $pair;

        $client = \Tremula\Client::fromStream($clientSock);

        try {
            // Pre-load server responses:
            // 1. Watch ack for id=1
            // 2. Interleaved Push event for id=1 arriving BEFORE pipeline replies
            // 3. Out-of-order pipeline replies: id=3 before id=2
            // 4. Push END_OF_STREAM for id=1
            $frames =
                (new Frame(Frame::TYPE_RESPONSE, 1, Cbor::encode(['path' => 'a'])))->encode()
                . (new Frame(Frame::TYPE_PUSH, 1, Cbor::encode(['kind' => 'watch', 'event' => 'change', 'path' => 'a.b', 'value' => 1])))->encode()
                . (new Frame(Frame::TYPE_RESPONSE, 3, Cbor::encode('second')))->encode()
                . (new Frame(Frame::TYPE_RESPONSE, 2, Cbor::encode('first')))->encode()
                . (new Frame(Frame::TYPE_PUSH, 1, Cbor::encode(['kind' => 'watch', 'event' => 'closed', 'path' => 'a']), Frame::FLAG_END_OF_STREAM))->encode();

            fwrite($serverSock, $frames);
            fflush($serverSock);

            $sub = $client->watch('a');
            self::assertSame(['path' => 'a'], $sub->getAck());

            $pipe = $client->pipeline([
                new Request('get', 'k1'),
                new Request('get', 'k2'),
            ]);
            self::assertSame(['first', 'second'], $pipe);

            // First event was buffered during pipeline() demuxing
            $ev1 = $sub->receive(0.5);
            self::assertSame(['kind' => 'watch', 'event' => 'change', 'path' => 'a.b', 'value' => 1], $ev1);

            // Second event carries END_OF_STREAM
            $ev2 = $sub->receive(0.5);
            self::assertSame(['kind' => 'watch', 'event' => 'closed', 'path' => 'a'], $ev2);
            self::assertTrue($sub->isClosed());
            self::assertNull($sub->receive(0.05));

            // Closed client throws NotSentException on subsequent requests
            $client->close();
            $this->expectException(\Tremula\Exception\NotSentException::class);
            $client->ping();
        } finally {
            $client->close();
            @fclose($serverSock);
        }
    }
}
