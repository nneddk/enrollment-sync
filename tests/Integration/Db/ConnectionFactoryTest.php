<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Integration\Db;

use EnrolmentSync\Config\DbConfig;
use EnrolmentSync\Db\ConnectionFactory;
use PDOException;
use PHPUnit\Framework\TestCase;

final class ConnectionFactoryTest extends TestCase
{
    public function testSessionTimeZoneIsUtc(): void
    {
        $pdo = ConnectionFactory::create(DbConfig::fromEnvironment(getenv()));

        self::assertSame('UTC', $pdo->query('SHOW TIME ZONE')->fetchColumn());
    }

    public function testTimestampsComeBackInUtc(): void
    {
        $pdo = ConnectionFactory::create(DbConfig::fromEnvironment(getenv()));

        $stored = $pdo->query("SELECT TIMESTAMPTZ '2026-03-11 09:00:00+13:00'")->fetchColumn();

        self::assertSame('2026-03-10 20:00:00+00', $stored);
    }

    public function testSqlErrorsThrowExceptions(): void
    {
        $pdo = ConnectionFactory::create(DbConfig::fromEnvironment(getenv()));

        $this->expectException(PDOException::class);

        $pdo->query('SELECT * FROM no_such_table');
    }

    public function testWrongPasswordThrowsAnException(): void
    {
        $env = ['DB_PASSWORD' => 'wrong-password'] + getenv();

        $this->expectException(PDOException::class);
        $this->expectExceptionMessageIsOrContains('password authentication failed');

        ConnectionFactory::create(DbConfig::fromEnvironment($env));
    }
}
