<?php

declare(strict_types=1);

namespace Tremula;

/**
 * What ClusterClient::withIdentity() returns. See IdentifiedClient.
 */
final class IdentifiedClusterClient
{
    use OperationsTrait;

    /** @internal */
    public function __construct(
        private readonly ClusterClient $client,
        private readonly Identity $identity,
    ) {
    }

    /**
     * Without a token, unlike ClusterClient::hello(): the connections are those of the application.
     *
     * @return array<string, mixed>
     */
    public function hello(): array
    {
        /** @var array<string, mixed> */
        return $this->call('hello');
    }

    /**
     * See ClusterClient::call().
     *
     * @param array<string, mixed>|null $opts
     */
    public function call(
        string|Request $opOrRequest,
        string|Bytes|null $path = null,
        mixed $value = null,
        ?array $opts = null,
    ): mixed {
        return $this->client->call($this->identity->on(Request::of($opOrRequest, $path, $value, $opts)));
    }

    /**
     * See ClusterClient::pipeline().
     *
     * @param list<Request> $requests
     * @return list<mixed>
     */
    public function pipeline(array $requests): array
    {
        return $this->client->pipeline(array_map($this->identity->on(...), $requests));
    }
}
