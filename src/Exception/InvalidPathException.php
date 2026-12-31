<?php

declare(strict_types=1);

namespace Tremula\Exception;

class InvalidPathException extends ClientException
{
    public function __construct(string $detail, int $code = 0, ?\Throwable $previous = null)
    {
        parent::__construct('INVALIDPATH', $detail, $code, $previous);
    }
}
