<?php

declare(strict_types=1);

namespace Tremula\Tests;

use PHPUnit\Framework\TestCase;
use Tremula\Request;
use Tremula\WriteIds;

final class WriteIdsTest extends TestCase
{
    public function testMonotonicityAndOldestTracking(): void
    {
        $ids = new WriteIds('sess-1');
        self::assertSame('sess-1', $ids->getSession());
        self::assertSame(0, $ids->unansweredCount());

        $w1 = $ids->take();
        self::assertSame(['sess-1', 1, 1], $w1->toArray());

        $w2 = $ids->take();
        self::assertSame(['sess-1', 2, 1], $w2->toArray());

        $w3 = $ids->take();
        self::assertSame(['sess-1', 3, 1], $w3->toArray());
        self::assertSame(3, $ids->unansweredCount());

        // Answering #2 out of order keeps oldest at #1
        $ids->answered($w2);
        $w4 = $ids->take();
        self::assertSame(['sess-1', 4, 1], $w4->toArray());

        // Answering #1 advances oldest to #3 (since #2 is already answered)
        $ids->answered($w1);
        $w5 = $ids->take();
        self::assertSame(['sess-1', 5, 3], $w5->toArray());

        // Answering all remaining resets oldest on next take
        $ids->answered($w3);
        $ids->answered($w4);
        $ids->answered($w5);
        self::assertSame(0, $ids->unansweredCount());

        $w6 = $ids->take();
        self::assertSame(['sess-1', 6, 6], $w6->toArray());
        $ids->answered($w6);
    }

    public function testAttachToRequestPreservesExistingOpts(): void
    {
        $ids = new WriteIds('abc');
        $w = $ids->take();

        $req = new Request('set', 'k', 'v', ['ttl_ms' => 5000]);
        $attached = $w->attach($req);

        self::assertNull($req->opts['write_id'] ?? null);
        self::assertSame(['ttl_ms' => 5000, 'write_id' => ['abc', 1, 1]], $attached->opts);
    }
}
