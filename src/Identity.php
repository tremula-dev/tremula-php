<?php

declare(strict_types=1);

namespace Tremula;

/**
 * Somebody who uses the application, so that a client can do something on their behalf.
 *
 * @internal
 */
final class Identity
{
    /** The name of the option. */
    public const OPTION = 'identity';

    /** Encoded already, so that nobody can change who this is afterwards. */
    public readonly string $cbor;

    public function __construct(mixed $value)
    {
        $isWireType = $value instanceof \stdClass
            || $value instanceof Bytes
            || $value instanceof TremulaSet
            || $value instanceof \DateTimeInterface;
        if (is_object($value) && !$isWireType) {
            $value = TremulaMapper::toValue($value);
            if ($value === []) {
                $value = new \stdClass();
            }
        }

        // This would make it the application itself.
        if ($value === null) {
            throw new \InvalidArgumentException(
                "An identity can't be null. Without one, a request is from the application itself",
            );
        }
        $this->cbor = Cbor::encode($value);
    }

    /**
     * The same request on behalf of this user, whatever identity it had.
     */
    public function on(Request $request): Request
    {
        return $request->withMergedOpts([self::OPTION => $this]);
    }
}
