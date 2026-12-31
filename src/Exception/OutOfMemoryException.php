<?php

declare(strict_types=1);

namespace Tremula\Exception;

class OutOfMemoryException extends ClientException
{
    public function __construct(
        string $detail = "OOM command not allowed when used memory > 'maxmemory'",
        int $code = 0,
        ?\Throwable $previous = null,
    ) {
        parent::__construct('OOM', $detail, $code, $previous);
    }
}
