<?php

declare(strict_types=1);

namespace Tremula\Tests;

use Tremula\Cbor;
use Tremula\Client;
use Tremula\Exception\ClientException;
use Tremula\Frame;
use Tremula\Request;

/**
 * A stream that answers all requests at once, and remembers them. This way, no other process is needed.
 */
final class FakeServer
{
    /** What the operations that look into their result need to find there. */
    public const ANSWER = ['digest' => 'd1', 'deleted' => ['d2']];

    private const SCHEME = 'tremula-fake';

    /** @var array<string, self> */
    private static array $servers = [];

    /** @var resource|null Set by PHP */
    public $context;
    private self $server;
    private string $received = '';
    private string $replies = '';
    private bool $hungUp = false;

    /** @var list<Request> */
    private array $seen = [];
    /** @var (\Closure(Request): mixed)|null */
    private ?\Closure $answer = null;

    /**
     * @param (\Closure(Request): mixed)|null $answer Returns a value, an exception, or false to hang up
     */
    public static function create(?\Closure $answer = null): self
    {
        if (!in_array(self::SCHEME, stream_get_wrappers(), true)) {
            stream_wrapper_register(self::SCHEME, self::class);
        }
        $server = new self();
        $server->answer = $answer ?? static fn (): array => self::ANSWER;
        self::$servers[(string) spl_object_id($server)] = $server;

        return $server;
    }

    public function connect(): Client
    {
        $stream = fopen(self::SCHEME . '://' . spl_object_id($this), 'r+');
        if ($stream === false) {
            throw new \RuntimeException('Unable to open the stream');
        }

        return Client::fromStream($stream);
    }

    /**
     * The requests since the last time, as arrays.
     *
     * @return list<list<mixed>>
     */
    public function drain(): array
    {
        $seen = array_map(static fn (Request $request): array => $request->toArray(), $this->seen);
        $this->seen = [];

        return $seen;
    }

    // --- What PHP calls ---

    public function stream_open(string $path): bool
    {
        $this->server = self::$servers[(string) parse_url($path, PHP_URL_HOST)];

        return true;
    }

    public function stream_write(string $data): int
    {
        $this->received .= $data;
        while (strlen($this->received) >= Frame::HEADER_SIZE) {
            $size = Frame::HEADER_SIZE + Frame::decodeHeader(substr($this->received, 0, Frame::HEADER_SIZE))['payloadLen'];
            if (strlen($this->received) < $size) {
                break;
            }
            $this->handle(Frame::decode(substr($this->received, 0, $size)));
            $this->received = substr($this->received, $size);
        }

        return strlen($data);
    }

    public function stream_read(int $count): string
    {
        $data = substr($this->replies, 0, $count);
        $this->replies = substr($this->replies, strlen($data));

        return $data;
    }

    public function stream_eof(): bool
    {
        return $this->hungUp && $this->replies === '';
    }

    public function stream_flush(): bool
    {
        return true;
    }

    public function stream_set_option(): bool
    {
        return false;
    }

    private function handle(Frame $frame): void
    {
        $request = new Request(...$frame->decodeValue());
        $this->server->seen[] = $request;
        $answer = $this->hungUp ? false : ($this->server->answer)($request);
        if ($answer === false) {
            $this->hungUp = true;
        } elseif ($frame->id !== Frame::CONNECTION_ID) {
            $reply = $answer instanceof ClientException
                ? new Frame(Frame::TYPE_ERROR, $frame->id, Cbor::encode(['code' => $answer->getErrorCode(), 'message' => $answer->getDetail()]))
                : new Frame(Frame::TYPE_RESPONSE, $frame->id, Cbor::encode($answer));
            $this->replies .= $reply->encode();
        }
    }
}
