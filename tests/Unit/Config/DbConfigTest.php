<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit\Config;

use EnrolmentSync\Config\ConfigException;
use EnrolmentSync\Config\DbConfig;
use PHPUnit\Framework\TestCase;

final class DbConfigTest extends TestCase
{
    private const VALID_ENV = [
        'DB_HOST' => 'db',
        'DB_PORT' => '5432',
        'DB_NAME' => 'sync',
        'DB_USER' => 'sync',
        'DB_PASSWORD' => 'secret',
    ];

    public function testReadsEverySetting(): void
    {
        $config = DbConfig::fromEnvironment(self::VALID_ENV);

        self::assertSame('db', $config->host);
        self::assertSame(5432, $config->port);
        self::assertSame('sync', $config->name);
        self::assertSame('sync', $config->user);
        self::assertSame('secret', $config->password);
    }

    public function testNamesTheMissingVariable(): void
    {
        $env = self::VALID_ENV;
        unset($env['DB_HOST']);

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessageIsOrContains('Missing required environment variable(s): DB_HOST');

        DbConfig::fromEnvironment($env);
    }

    public function testTreatsAnEmptyVariableAsMissing(): void
    {
        $env = ['DB_PASSWORD' => ''] + self::VALID_ENV;

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessageIsOrContains('Missing required environment variable(s): DB_PASSWORD');

        DbConfig::fromEnvironment($env);
    }

    public function testListsEveryMissingVariableAtOnce(): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessageIsOrContains(
            'Missing required environment variable(s): DB_HOST, DB_PORT, DB_NAME, DB_USER, DB_PASSWORD',
        );

        DbConfig::fromEnvironment([]);
    }

    public function testRejectsAPortThatIsNotANumber(): void
    {
        $env = ['DB_PORT' => 'abc'] + self::VALID_ENV;

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessageIsOrContains('DB_PORT must be a whole number from 1 to 65535, got "abc"');

        DbConfig::fromEnvironment($env);
    }
}
