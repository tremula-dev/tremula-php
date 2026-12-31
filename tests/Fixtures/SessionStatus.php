<?php

declare(strict_types=1);

namespace Tremula\Tests\Fixtures;

enum SessionStatus: string
{
    case Active = 'active';
    case Idle = 'idle';
    case Expired = 'expired';
}
