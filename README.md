# tremula-php

Official PHP client for [Tremula](https://github.com/stephenbelanger/tremula) — a multiplexed binary CBOR client and topology-aware cluster client with zero runtime dependencies.

## Requirements

- PHP 8.2 or newer (64-bit)
- No runtime Composer dependencies (uses standard PHP streams, `openssl` for TLS, `unix://` for Unix domain sockets)

## Installation

```bash
composer require tremula/tremula
```

## Standalone Usage

```php
<?php

declare(strict_types=1);

use Tremula\Bytes;
use Tremula\Client;
use Tremula\Request;

$client = new Client(host: '127.0.0.1', port: 7420);

// Basic tree operations
$client->set('users.42', ['name' => 'Ada', 'role' => 'admin'], ttlMs: 60_000);
$user = $client->get('users.42');
$name = $client->get('users.42.name'); // "Ada"

// Filter queries
$client->set('cart', [
    ['sku' => 'A1', 'qty' => 1],
    ['sku' => 'B2', 'qty' => 3],
    ['sku' => 'C3', 'qty' => 2],
]);
$skus = $client->get('cart[?(@.qty > 1)].sku'); // ['B2', 'C3']

// Binary values (CBOR major type 2)
$client->set('blobs.avatar', new Bytes("\x89PNG\r\n\x1a\n"));

// Prepared path handles ("PH")
$handle = $client->preparePath('users.42.name');
$cached = $client->get($handle);

// Pipelining (coalesced writes)
$results = $client->pipeline([
    new Request('incr', 'hits'),
    new Request('incr', 'hits', 5),
    new Request('get', 'hits'),
]);

// Fire-and-forget NO_REPLY
$client->sendNoReply('incr', 'hits');

// Live Push subscriptions (multiplexed on the same connection)
$sub = $client->watch('users');
$client->set('users.42.role', 'owner');
$event = $sub->receive(timeoutSeconds: 2.0);
$client->unsubscribe($sub);

$client->close();
```

### Authentication, TLS & Unix Sockets

```php
// ACL token authentication
$client = new Client(host: '127.0.0.1', port: 7420, token: 'secret');

// TLS with custom CA / SNI
$tlsClient = new Client(
    host: 'tremula.example.com',
    port: 7420,
    token: 'secret',
    tls: ['cafile' => '/etc/ssl/certs/ca-bundle.crt'],
    tlsName: 'tremula.example.com',
);

// Unix domain socket
$unixClient = Client::unix('/tmp/tremula.sock');
```

## Object Mapping

Store and hydrate strongly-typed PHP 8.2+ `readonly` DTOs, mutable DTOs, nested objects, `BackedEnum`/`UnitEnum`, `DateTimeImmutable`, `Bytes`, and `TremulaSet` with zero runtime dependencies using `#[TremulaField]`, `#[TremulaArray]`, and `setObject` / `mergeObject` / `getAs` (available on both `Client` and `ClusterClient`):

```php
<?php

declare(strict_types=1);

use Tremula\Attribute\TremulaArray;
use Tremula\Attribute\TremulaField;
use Tremula\Client;

enum SessionStatus: string
{
    case Active = 'active';
    case Idle = 'idle';
}

final readonly class CartItem
{
    public function __construct(
        public string $sku,
        public int $qty,
        #[TremulaField(name: 'unit_price')]
        public float $unitPrice,
    ) {}
}

final readonly class Session
{
    /** @param list<CartItem> $cart */
    public function __construct(
        #[TremulaField(name: 'user_id')]
        public string $userId,
        public int $views = 0,
        public SessionStatus $status = SessionStatus::Active,
        #[TremulaArray(CartItem::class)]
        public array $cart = [],
        #[TremulaField(ignore: true)]
        public string $localOnly = 'ephemeral',
    ) {}
}

$client = new Client('127.0.0.1', 7420);

$client->setObject('sessions.s1', new Session(
    userId: 'u42',
    cart: [new CartItem('A1', 2, 19.99)],
), ttlMs: 60_000);

// Surgically mutate a single field in Tremula, then hydrate the full DTO
$client->incr('sessions.s1.views');
$session = $client->getAs('sessions.s1', Session::class);
// $session->views === 1, $session->cart[0] instanceof CartItem
```

## Cluster Usage

`ClusterClient` discovers cluster topology via `cluster.topology`, routes writes to slot primaries and reads to primaries or in-sync replicas using FNV-1a 64-bit slot routing, enforces 1,500 ms read-your-writes stickiness per slot, and attaches per-slot idempotent `write_id`s so writes safely retry across `TRYAGAIN` and node failovers.

```php
<?php

declare(strict_types=1);

use Tremula\ClusterClient;
use Tremula\Request;

$cluster = new ClusterClient(
    seeds: [
        ['127.0.0.1', 7420],
        ['127.0.0.1', 7421],
        ['127.0.0.1', 7422],
    ],
    token: 'secret',
    writeTimeout: 10.0,
);

$cluster->set('sessions.s1.user', 'ada', consistency: 'replicated');
$cluster->set('sessions.s2.user', 'grace', consistency: 'durable');

// Read-your-writes routes immediately to slot primary
$user = $cluster->get('sessions.s1.user');

// Multi-slot pipeline automatically groups by target node and preserves order
$values = $cluster->pipeline([
    new Request('get', 'sessions.s1.user'),
    new Request('get', 'sessions.s2.user'),
]);

$cluster->close();
```

## Gates, Objects, and Plugins

On behalf of somebody who uses the application, for clusters with gates that decide about access:

```php
$ada = $client->withIdentity(['user' => 17]);
$ada->get('orders.1'); // throws a ClientException with the code DENIED if that isn't for them
```

The identity can be anything that CBOR has, and only the gates know what it means. A request without one is from the application itself, so `withIdentity(null)` is a `TypeError`. The view uses the connections of the client, and has all of its operations, except `auth` and `close`. Its identity wins over an option `identity` of a single request.

Having an object do something, with a component that has methods:

```php
$client->callMethod('sales.shoes.reserve', ['quantity' => 2]); // throws with the code REFUSED if the method says no
```

Attaching such a component or a gate to objects on all nodes, while they are in use:

```php
$order = $client->pluginPut(file_get_contents('order.wasm'));
$client->pluginAttach('orders.*', 'order', $order, report: true); // only counts what it would refuse
$client->gateCheck('orders');                                     // tells what is there already that it would refuse
$client->pluginAttach('orders.*', 'order', report: false);        // throws if there is any
$client->pluginRollBack('orders.*', 'order');
```

All of this is on `ClusterClient`, too. It repeats requests that fail for the time being, but never `pluginRollBack`, which would undo itself, unless it certainly wasn't sent. In a pipeline, that goes for every request that attaches, detaches or prunes plugins, because repeating one could undo a later one.

## Error Handling

All exceptions inherit from `Tremula\Exception\TremulaException`:

- `Tremula\Exception\ClientException` — server command errors (`getErrorCode()`, `getDetail()`)
  - `Tremula\Exception\WrongTypeException` (`WRONGTYPE`)
  - `Tremula\Exception\InvalidPathException` (`INVALIDPATH`)
  - `Tremula\Exception\OutOfMemoryException` (`OOM`)
- `Tremula\Exception\ProtocolException` — wire framing or CBOR decode errors
- `Tremula\Exception\NotSentException` — request could not be sent because the connection was already closed

## Testing

```bash
# Unit tests (CBOR, framing, official hex vectors, FNV-1a routing, write_id)
./vendor/bin/phpunit --testsuite unit

# Full suite including live standalone & 3-node cluster integration tests
TREMULA_BIN=/path/to/tremula ./vendor/bin/phpunit
```

## License

MIT — see [LICENSE](LICENSE).
