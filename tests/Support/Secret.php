<?php

namespace ODR\Tests\Support;

/**
 * A value (password, token) that hides itself when printed, var_dumped, json-encoded, serialized or
 * var_exported.  The value lives in a side table, not in a property, so dumpers never see it.
 * Call reveal() at the one place that really needs it.
 */
final class Secret implements \JsonSerializable, \Stringable
{
    public const MASK = '[secret hidden]';

    /** @var \WeakMap<Secret,string>|null */
    private static ?\WeakMap $values = null;

    public function __construct(string $value)
    {
        self::$values ??= new \WeakMap();
        self::$values[$this] = $value;
        // so failure messages that happen to contain it get masked too
        Redactor::addKnown($value);
    }

    public function reveal(): string
    {
        return self::$values[$this] ?? '';
    }

    public function __toString(): string
    {
        return self::MASK;
    }

    public function jsonSerialize(): string
    {
        return self::MASK;
    }

    public function __debugInfo(): array
    {
        return array('value' => self::MASK);
    }

    public function __serialize(): array
    {
        return array('value' => self::MASK);
    }

    public function __unserialize(array $data): void
    {
        throw new \LogicException('A Secret cannot be unserialized.');
    }

    public function __clone()
    {
        throw new \LogicException('A Secret cannot be cloned.');
    }
}
