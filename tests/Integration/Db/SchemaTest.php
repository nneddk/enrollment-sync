<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Integration\Db;

use EnrolmentSync\Config\DbConfig;
use EnrolmentSync\Db\ConnectionFactory;
use EnrolmentSync\Db\Schema;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;

final class SchemaTest extends TestCase
{
    // PostgreSQL error codes (SQLSTATE).
    private const UNIQUE_VIOLATION = '23505';
    private const CHECK_VIOLATION = '23514';

    private PDO $pdo;

    protected function setUp(): void
    {
        $this->pdo = ConnectionFactory::create(DbConfig::fromEnvironment(getenv()));
        $this->pdo->exec('DROP TABLE IF EXISTS enrolments, users');
    }

    public function testCreatingTheSchemaTwiceIsSafe(): void
    {
        Schema::create($this->pdo);
        Schema::create($this->pdo);

        $tables = $this->pdo->query(
            "SELECT table_name FROM information_schema.tables
             WHERE table_schema = 'public' ORDER BY table_name",
        )->fetchAll(PDO::FETCH_COLUMN);
        self::assertSame(['enrolments', 'users'], $tables);
    }

    public function testKnowsWhetherTheTablesExist(): void
    {
        self::assertFalse(Schema::exists($this->pdo));

        Schema::create($this->pdo);

        self::assertTrue(Schema::exists($this->pdo));
    }

    public function testRejectsASecondUserWithTheSameEmail(): void
    {
        Schema::create($this->pdo);
        $this->insertUser('a@example.com');

        $this->assertSqlState(self::UNIQUE_VIOLATION, fn () => $this->insertUser('a@example.com'));
    }

    public function testRejectsASecondEnrolmentInTheSameCourse(): void
    {
        Schema::create($this->pdo);
        $userId = $this->insertUser('a@example.com');
        $this->insertEnrolment($userId, role: 'student');

        $this->assertSqlState(
            self::UNIQUE_VIOLATION,
            fn () => $this->insertEnrolment($userId, role: 'teacher'),
        );
    }

    public function testRejectsAnUnknownRole(): void
    {
        Schema::create($this->pdo);
        $userId = $this->insertUser('a@example.com');

        $this->assertSqlState(self::CHECK_VIOLATION, fn () => $this->insertEnrolment($userId, role: 'tutor'));
    }

    public function testRejectsAnUnknownStatus(): void
    {
        Schema::create($this->pdo);
        $userId = $this->insertUser('a@example.com');

        $this->assertSqlState(
            self::CHECK_VIOLATION,
            fn () => $this->insertEnrolment($userId, status: 'completed'),
        );
    }

    public function testRejectsAnEnrolmentThatEndsBeforeItStarts(): void
    {
        Schema::create($this->pdo);
        $userId = $this->insertUser('a@example.com');

        $this->assertSqlState(
            self::CHECK_VIOLATION,
            fn () => $this->insertEnrolment($userId, startsAt: '2026-03-02 00:00Z', endsAt: '2026-03-01 00:00Z'),
        );
    }

    public function testAcceptsAnEnrolmentThatEndsWhenItStarts(): void
    {
        Schema::create($this->pdo);
        $userId = $this->insertUser('a@example.com');

        $this->insertEnrolment($userId, startsAt: '2026-03-01 00:00Z', endsAt: '2026-03-01 00:00Z');

        self::assertSame(1, $this->pdo->query('SELECT count(*) FROM enrolments')->fetchColumn());
    }

    private function insertUser(string $email): int
    {
        $statement = $this->pdo->prepare(
            "INSERT INTO users (email, first_name, last_name, source_updated_at)
             VALUES (?, 'Ana', 'Lee', '2026-01-01 00:00Z') RETURNING id",
        );
        $statement->execute([$email]);

        return $statement->fetchColumn();
    }

    private function insertEnrolment(
        int $userId,
        string $role = 'student',
        string $status = 'active',
        string $startsAt = '2026-03-01 00:00Z',
        string $endsAt = '2026-11-01 00:00Z',
    ): void {
        $statement = $this->pdo->prepare(
            "INSERT INTO enrolments (user_id, course_code, role, starts_at, ends_at, status, source_updated_at)
             VALUES (?, 'PHY210', ?, ?, ?, ?, '2026-01-01 00:00Z')",
        );
        $statement->execute([$userId, $role, $startsAt, $endsAt, $status]);
    }

    private function assertSqlState(string $expected, callable $action): void
    {
        try {
            $action();
        } catch (PDOException $e) {
            self::assertSame($expected, $e->getCode());

            return;
        }
        self::fail("Expected SQLSTATE {$expected}, but the statement succeeded.");
    }
}
