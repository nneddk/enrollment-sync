<?php

declare(strict_types=1);

namespace EnrolmentSync\Config;

/**
 * Database connection settings, read from environment variables.
 */
final readonly class DbConfig
{
    private const REQUIRED = ['DB_HOST', 'DB_PORT', 'DB_NAME', 'DB_USER', 'DB_PASSWORD'];

    public function __construct(
        public string $host,
        public int $port,
        public string $name,
        public string $user,
        public string $password,
    ) {
    }

    /**
     * @param array<string, string> $env environment variables, e.g. from getenv()
     *
     * @throws ConfigException if a variable is missing or empty, or the port isn't a valid number
     */
    public static function fromEnvironment(array $env): self
    {
        $missing = array_filter(
            self::REQUIRED,
            fn (string $name): bool => ($env[$name] ?? '') === '',
        );
        if ($missing !== []) {
            throw new ConfigException(
                'Missing required environment variable(s): ' . implode(', ', $missing),
            );
        }

        $port = filter_var(
            $env['DB_PORT'],
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1, 'max_range' => 65535]],
        );
        if ($port === false) {
            throw new ConfigException(
                "DB_PORT must be a whole number from 1 to 65535, got \"{$env['DB_PORT']}\"",
            );
        }

        return new self(
            host: $env['DB_HOST'],
            port: $port,
            name: $env['DB_NAME'],
            user: $env['DB_USER'],
            password: $env['DB_PASSWORD'],
        );
    }
}
