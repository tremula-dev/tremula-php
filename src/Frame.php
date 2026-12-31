<?php

declare(strict_types=1);

namespace Tremula;

use Tremula\Exception\ClientException;
use Tremula\Exception\ProtocolException;

/**
 * 8-byte big-endian Tremula wire frame:
 *   byte 0:     (version << 4) | type  (version = 1)
 *   byte 1:     flags
 *   bytes 2..3: id (uint16 big-endian)
 *   bytes 4..7: payload length (uint32 big-endian, max 64 MiB)
 *   bytes 8..:  CBOR payload
 */
final class Frame
{
    public const PROTOCOL_VERSION = 1;
    public const HEADER_SIZE = 8;
    public const MAX_PAYLOAD_BYTES = 67_108_864; // 64 MiB
    public const CONNECTION_ID = 0;

    public const TYPE_REQUEST = 1;
    public const TYPE_RESPONSE = 2;
    public const TYPE_ERROR = 3;
    public const TYPE_PUSH = 4;

    public const FLAG_NONE = 0x00;
    public const FLAG_NO_REPLY = 0x01;
    public const FLAG_FORWARDED = 0x04;
    public const FLAG_END_OF_STREAM = 0x08;

    public function __construct(
        public readonly int $type,
        public readonly int $id,
        public readonly string $payload,
        public readonly int $flags = self::FLAG_NONE,
    ) {
    }

    public static function request(Request $request, int $id, int $flags = self::FLAG_NONE): self
    {
        return new self(self::TYPE_REQUEST, $id, $request->encode(), $flags);
    }

    public function encode(): string
    {
        self::validateTypeAndFlags($this->type, $this->flags);

        if ($this->id < 0 || $this->id > 0xffff) {
            throw new ProtocolException("Frame id out of uint16 range: {$this->id}");
        }
        if (($this->flags & self::FLAG_NO_REPLY) !== 0 && $this->id !== self::CONNECTION_ID) {
            throw new ProtocolException('NO_REPLY request frames must use id 0');
        }

        $payloadLen = strlen($this->payload);
        if ($payloadLen > self::MAX_PAYLOAD_BYTES) {
            throw new ClientException(
                'TOOBIG',
                "Encoded payload of {$payloadLen} bytes exceeds the " . self::MAX_PAYLOAD_BYTES . '-byte frame limit',
            );
        }

        $b0 = (self::PROTOCOL_VERSION << 4) | $this->type;

        return pack('CCnN', $b0, $this->flags, $this->id, $payloadLen) . $this->payload;
    }

    /**
     * @return array{type: int, flags: int, id: int, payloadLen: int}
     */
    public static function decodeHeader(string $headerBytes, int $maxPayload = self::MAX_PAYLOAD_BYTES): array
    {
        if (strlen($headerBytes) !== self::HEADER_SIZE) {
            throw new ProtocolException('Invalid frame header length');
        }

        /** @var array{b0: int, flags: int, id: int, len: int} $u */
        $u = unpack('Cb0/Cflags/nid/Nlen', $headerBytes);
        $version = $u['b0'] >> 4;
        if ($version !== self::PROTOCOL_VERSION) {
            throw new ProtocolException("Unsupported wire protocol version: {$version}");
        }

        $type = $u['b0'] & 0x0f;
        $flags = $u['flags'];
        self::validateTypeAndFlags($type, $flags);

        $payloadLen = $u['len'];
        if ($payloadLen > $maxPayload) {
            throw new ProtocolException("Frame payload of {$payloadLen} bytes exceeds limit of {$maxPayload}");
        }

        return [
            'type' => $type,
            'flags' => $flags,
            'id' => $u['id'],
            'payloadLen' => $payloadLen,
        ];
    }

    public static function decode(string $bytes, int $maxPayload = self::MAX_PAYLOAD_BYTES): self
    {
        $total = strlen($bytes);
        if ($total < self::HEADER_SIZE) {
            throw new ProtocolException('Truncated wire frame header');
        }

        $header = self::decodeHeader(substr($bytes, 0, self::HEADER_SIZE), $maxPayload);
        $expected = self::HEADER_SIZE + $header['payloadLen'];
        if ($total < $expected) {
            throw new ProtocolException('Truncated wire frame payload');
        }
        if ($total > $expected) {
            throw new ProtocolException('Trailing bytes after wire frame');
        }

        $payload = $header['payloadLen'] === 0 ? '' : substr($bytes, self::HEADER_SIZE, $header['payloadLen']);

        return new self($header['type'], $header['id'], $payload, $header['flags']);
    }

    public function decodeValue(): mixed
    {
        return Cbor::decode($this->payload);
    }

    public function decodeError(): ClientException
    {
        $val = Cbor::decode($this->payload);
        if (is_array($val)) {
            $code = is_string($val['code'] ?? null) ? $val['code'] : 'ERR';
            $message = is_string($val['message'] ?? null) ? $val['message'] : 'Unknown error';

            return ClientException::fromCode($code, $message);
        }

        return new ClientException('ERR', is_scalar($val) ? (string) $val : 'Unknown error');
    }

    public function isEndOfStream(): bool
    {
        return ($this->flags & self::FLAG_END_OF_STREAM) !== 0;
    }

    private static function validateTypeAndFlags(int $type, int $flags): void
    {
        $allowed = match ($type) {
            self::TYPE_REQUEST => self::FLAG_NO_REPLY | self::FLAG_FORWARDED,
            self::TYPE_PUSH => self::FLAG_END_OF_STREAM,
            self::TYPE_RESPONSE, self::TYPE_ERROR => self::FLAG_NONE,
            default => throw new ProtocolException("Unknown frame type: {$type}"),
        };

        if (($flags & ~$allowed) !== 0) {
            throw new ProtocolException(sprintf('Invalid flags 0x%02x on frame type %d', $flags, $type));
        }
    }
}
