<?php

declare(strict_types=1);

namespace Tremula\Attribute;

use Attribute;

/**
 * Declares the element type for array or TremulaSet properties/parameters during hydration.
 */
#[Attribute(Attribute::TARGET_PROPERTY | Attribute::TARGET_PARAMETER)]
final class TremulaArray
{
    public function __construct(
        public readonly string $elementType,
    ) {
    }
}
