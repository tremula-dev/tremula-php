<?php

declare(strict_types=1);

namespace Tremula;

/**
 * What Client::withIdentity() returns: the same connection, but all requests have the identity. It isn't a
 * Client, so that nothing can be used by mistake that wouldn't add that.
 */
final class IdentifiedClient
{
    use OperationsTrait;
    use ConnectionOperationsTrait;

    /** @internal */
    public function __construct(
        private readonly Client $client,
        private readonly Identity $identity,
    ) {
    }

    /**
     * Without a token, unlike Client::hello(): the connection is that of the application.
     *
     * @return array<string, mixed>
     */
    public function hello(): array
    {
        /** @var array<string, mixed> */
        return $this->call('hello');
    }

    /**
     * See Client::call().
     *
     * @param array<string, mixed>|null $opts
     */
    public function call(
        string|Request $opOrRequest,
        string|Bytes|null $path = null,
        mixed $value = null,
        ?array $opts = null,
        bool $forwarded = false,
        ?float $timeout = null,
    ): mixed {
        $request = Request::of($opOrRequest, $path, $value, $opts);

        return $this->client->call($this->identity->on($request), forwarded: $forwarded, timeout: $timeout);
    }

    /**
     * See Client::sendNoReply().
     *
     * @param array<string, mixed>|null $opts
     */
    public function sendNoReply(
        string|Request $opOrRequest,
        string|Bytes|null $path = null,
        mixed $value = null,
        ?array $opts = null,
    ): void {
        $this->client->sendNoReply($this->identity->on(Request::of($opOrRequest, $path, $value, $opts)));
    }

    /**
     * See Client::pipeline().
     *
     * @param list<Request> $requests
     * @return list<mixed>
     */
    public function pipeline(array $requests, ?float $timeout = null): array
    {
        return $this->client->pipeline(array_map($this->identity->on(...), $requests), $timeout);
    }

    /**
     * See Client::subscribe().
     */
    public function subscribe(Request $request, int $bufferSize = 64, bool $forwarded = false): Subscription
    {
        return $this->client->subscribe($this->identity->on($request), $bufferSize, $forwarded);
    }

    /**
     * See Client::unsubscribe().
     */
    public function unsubscribe(Subscription $sub): bool
    {
        return $this->client->unsubscribe($sub);
    }
}
