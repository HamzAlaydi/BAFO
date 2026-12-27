<?php

declare(strict_types=1);

namespace App\Modules\Assistant\Services;

/**
 * Whether «مساعد بافو» is on (`bafo.assistant.driver`: mantle or fake; anything else is off).
 * GET /app-config exposes it as `features.assistant`.
 */
final class AssistantManager
{
    public const string MANTLE = 'mantle';

    public const string FAKE = 'fake';

    public function driverName(): string
    {
        $driver = config('bafo.assistant.driver');

        return in_array($driver, [self::MANTLE, self::FAKE], true) ? $driver : 'disabled';
    }

    public function enabled(): bool
    {
        if ($this->driverName() === self::MANTLE) {
            return (string) config('bafo.assistant.mantle.model') !== '' && (string) config('bafo.assistant.mantle.region') !== '';
        }

        return $this->driverName() === self::FAKE;
    }
}
