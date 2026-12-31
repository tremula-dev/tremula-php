<?php

declare(strict_types=1);

namespace Tremula\Exception;

class WrongTypeException extends ClientException
{
    public function __construct(string $detail, int $code = 0, ?\Throwable $previous = null)
    {
        parent::__construct('WRONGTYPE', $detail, $code, $previous);
    }
}
