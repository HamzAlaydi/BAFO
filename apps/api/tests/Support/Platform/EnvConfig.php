<?php

declare(strict_types=1);

namespace Tests\Support\Platform;

/**
 * Evaluates a configuration file under a temporary environment, as a container started with those
 * variables would see it, then restores the process environment.
 */
final class EnvConfig
{
    /**
     * @param  string  $file  a path relative to the application root, e.g. `config/filesystems.php`
     * @param  array<string, string|null>  $env  null unsets the variable
     * @return array<string, mixed>
     */
    public static function load(string $file, array $env): array
    {
        $saved = [];

        foreach ($env as $key => $value) {
            $saved[$key] = [$_ENV[$key] ?? null, $_SERVER[$key] ?? null, getenv($key)];

            if ($value === null) {
                unset($_ENV[$key], $_SERVER[$key]);
                putenv($key);
            } else {
                $_ENV[$key] = $_SERVER[$key] = $value;
                putenv("{$key}={$value}");
            }
        }

        try {
            /** @var array<string, mixed> $config */
            $config = require base_path($file);

            return $config;
        } finally {
            foreach ($saved as $key => [$envValue, $serverValue, $putValue]) {
                if ($envValue === null) {
                    unset($_ENV[$key]);
                } else {
                    $_ENV[$key] = $envValue;
                }

                if ($serverValue === null) {
                    unset($_SERVER[$key]);
                } else {
                    $_SERVER[$key] = $serverValue;
                }

                $putValue === false ? putenv($key) : putenv("{$key}={$putValue}");
            }
        }
    }
}
