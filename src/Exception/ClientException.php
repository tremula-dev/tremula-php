<?php

declare(strict_types=1);

namespace Tremula\Exception;

class ClientException extends TremulaException
{
    public function __construct(
        private readonly string $errorCode,
        private readonly string $detail,
        int $code = 0,
        ?\Throwable $previous = null,
    ) {
        parent::__construct("{$errorCode} {$detail}", $code, $previous);
    }

    public function getErrorCode(): string
    {
        return $this->errorCode;
    }

    public function getDetail(): string
    {
        return $this->detail;
    }

    public static function fromCode(string $errorCode, string $detail): self
    {
        return match ($errorCode) {
            'WRONGTYPE' => new WrongTypeException($detail),
            'INVALIDPATH' => new InvalidPathException($detail),
            'OOM' => new OutOfMemoryException($detail),
            default => new self($errorCode, $detail),
        };
    }
}
