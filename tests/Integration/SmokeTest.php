<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Integration;

use PDO;
use PHPUnit\Framework\TestCase;

final class SmokeTest extends TestCase
{
    public function testConnectsToTheTestDatabase(): void
    {
        $dsn = sprintf(
            'pgsql:host=%s;port=%s;dbname=%s',
            getenv('DB_HOST'),
            getenv('DB_PORT'),
            getenv('DB_NAME'),
        );
        $pdo = new PDO($dsn, getenv('DB_USER'), getenv('DB_PASSWORD'));

        $database = $pdo->query('SELECT current_database()')->fetchColumn();

        self::assertSame('sync_test', $database);
    }
}
