<?php

declare(strict_types=1);

namespace Tremula\Attribute;

use Attribute;

/**
 * Customizes the wire field name or ignores a property/parameter during object mapping.
 */
#[Attribute(Attribute::TARGET_PROPERTY | Attribute::TARGET_PARAMETER)]
final class TremulaField
{
    public function __construct(
        public readonly ?string $name = null,
        public readonly bool $ignore = false,
    ) {
    }
}
