<?php

declare(strict_types=1);

namespace Tremula\Tests;

use PHPUnit\Framework\TestCase;
use Tremula\ShardRouter;

final class ShardRouterTest extends TestCase
{
    public function testOfficialSlotRoutingTestVectors(): void
    {
        $router = new ShardRouter(
            slotCount: 256,
            defaultDepth: 1,
            rules: ['sessions' => 2],
        );

        self::assertSame(99, $router->route('counter'));
        self::assertSame(51, $router->route('users.42.name'));
        self::assertSame(140, $router->route('sessions.s1.user'));
        self::assertSame(165, $router->route('sessions.s2'));
    }

    public function testScatterPathsReturnNull(): void
    {
        $router = new ShardRouter(256, 1, ['sessions' => 2]);

        self::assertNull($router->route('.'));
        self::assertNull($router->route(''));
        self::assertNull($router->route('sessions'));
        self::assertNull($router->route('sessions.*.user'));
        self::assertNull($router->route('sessions..user'));
        self::assertNull($router->route('*'));
    }

    public function testFilterAndIndexPathsPreserveLeadingKeys(): void
    {
        $router = new ShardRouter(256, 1, ['sessions' => 2]);

        self::assertSame(140, $router->route('sessions.s1.cart[?(@.qty > 1)].sku'));
        self::assertSame(140, $router->route('sessions.s1[0]'));
        self::assertSame(51, $router->route('users.42..email'));
        self::assertSame(51, $router->route('users.*.name'));
    }

    public function testLongestPrefixRuleWins(): void
    {
        $router = new ShardRouter(256, 1, [
            'tenants' => 2,
            'tenants.acme' => 3,
        ]);

        // Under 'tenants' (depth 2)
        self::assertNotNull($router->route('tenants.beta'));
        self::assertSame($router->route('tenants.beta'), $router->route('tenants.beta.users'));

        // Under 'tenants.acme' (depth 3)
        self::assertNull($router->route('tenants.acme'));
        self::assertNotNull($router->route('tenants.acme.u1'));
        self::assertSame($router->route('tenants.acme.u1'), $router->route('tenants.acme.u1.profile'));
    }
}
