<?php

declare(strict_types=1);

namespace Tremula\Tests\Fixtures;

use Tremula\Attribute\TremulaArray;
use Tremula\Attribute\TremulaField;
use Tremula\Bytes;
use Tremula\TremulaSet;

final readonly class Session
{
    /**
     * @param list<CartItem> $cart
     */
    public function __construct(
        #[TremulaField(name: 'user_id')]
        public string $userId,
        public int $views = 0,
        public SessionStatus $status = SessionStatus::Active,
        #[TremulaArray(CartItem::class)]
        public array $cart = [],
        #[TremulaArray('string')]
        public ?TremulaSet $tags = null,
        public ?Bytes $token = null,
        #[TremulaField(name: 'created_at')]
        public ?\DateTimeImmutable $createdAt = null,
        #[TremulaField(ignore: true)]
        public string $localOnly = 'ephemeral',
    ) {
    }
}
