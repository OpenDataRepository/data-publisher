<?php

namespace ODR\Tests\Support;

/**
 * Everything a test creates (accounts, databases, files, cache keys) registers an undo here; the
 * PHPUnit extension runs them in reverse order at the end of the run.  The fixture layer (a later
 * work package) registers through this; the infrastructure only clears the test Redis prefix.
 */
final class CleanupRegistry
{
    /** @var array<int,array{0:string,1:callable}> */
    private static array $actions = array();

    public static function register(string $label, callable $undo): void
    {
        self::$actions[] = array($label, $undo);
    }

    /** @return string[] failures, already redacted */
    public static function runAll(): array
    {
        $failures = array();
        while (($a = array_pop(self::$actions)) !== null) {
            try {
                ($a[1])();
            } catch (\Throwable $e) {
                $failures[] = $a[0].': '.Redactor::mask($e->getMessage());
            }
        }
        return $failures;
    }

    public static function pending(): int
    {
        return count(self::$actions);
    }
}
