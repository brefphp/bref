<?php declare(strict_types=1);

namespace Tideways;

use Throwable;

/**
 * Fake of the class the Tideways extension provides, records the calls.
 *
 * Not autoloaded: the Tideways integration checks whether the class exists to know if the extension is loaded.
 */
class Profiler
{
    /** @var list<string> */
    public static array $calls = [];

    public static function start(): void
    {
        self::$calls[] = 'start';
    }

    public static function stop(): void
    {
        self::$calls[] = 'stop';
    }

    public static function ignoreTransaction(): void
    {
        self::$calls[] = 'ignoreTransaction';
    }

    public static function markAsWebTransaction(): void
    {
        self::$calls[] = 'markAsWebTransaction';
    }

    public static ?string $transactionName = null;

    public static function setTransactionName(string $name): void
    {
        self::$calls[] = "setTransactionName($name)";
    }

    public static function getTransactionName(): ?string
    {
        return self::$transactionName;
    }

    public static function logException(Throwable $exception): void
    {
        self::$calls[] = 'logException(' . $exception->getMessage() . ')';
    }
}
