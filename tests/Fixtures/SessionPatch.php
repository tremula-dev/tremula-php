<?php

declare(strict_types=1);

namespace Tremula\Tests\Fixtures;

use Tremula\Attribute\TremulaField;

final class SessionPatch
{
    #[TremulaField(name: 'user_id')]
    public string $userId;

    public SessionStatus $status;
}
