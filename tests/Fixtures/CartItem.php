<?php

declare(strict_types=1);

namespace Tremula\Tests\Fixtures;

use Tremula\Attribute\TremulaField;

final readonly class CartItem
{
    public function __construct(
        public string $sku,
        public int $qty,
        #[TremulaField(name: 'unit_price')]
        public float $unitPrice,
    ) {
    }
}
