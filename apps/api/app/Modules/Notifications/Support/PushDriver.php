<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Support;

/**
 * The configured push driver (`bafo.notifications.push.driver`, `PUSH_DRIVER`).
 */
final class PushDriver
{
    public const string LOG = 'log';

    public const string SNS = 'sns';

    public static function current(): string
    {
        $driver = config('bafo.notifications.push.driver', self::LOG);

        return is_string($driver) ? $driver : '?';
    }

    /** Whether device endpoints live in Amazon SNS (registration and clean-up jobs run). */
    public static function usesSns(): bool
    {
        return self::current() === self::SNS;
    }
}
