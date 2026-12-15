<?php

declare(strict_types=1);

namespace EnrolmentSync\Db;

use PDO;
use Throwable;

/**
 * Creates the database tables. Safe to run again: existing tables are left as they are.
 */
final class Schema
{
    private const STATEMENTS = [
        <<<'SQL'
        CREATE TABLE IF NOT EXISTS users (
            id                BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
            email             TEXT NOT NULL,
            first_name        TEXT NOT NULL,
            last_name         TEXT NOT NULL,
            source_updated_at TIMESTAMPTZ NOT NULL,
            created_at        TIMESTAMPTZ NOT NULL DEFAULT now(),
            updated_at        TIMESTAMPTZ NOT NULL DEFAULT now(),
            CONSTRAINT users_email_key UNIQUE (email)
        )
        SQL,
        <<<'SQL'
        CREATE TABLE IF NOT EXISTS enrolments (
            id                BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
            user_id           BIGINT NOT NULL REFERENCES users (id),
            course_code       TEXT NOT NULL,
            role              TEXT NOT NULL,
            starts_at         TIMESTAMPTZ NOT NULL,
            ends_at           TIMESTAMPTZ NOT NULL,
            status            TEXT NOT NULL,
            source_updated_at TIMESTAMPTZ NOT NULL,
            created_at        TIMESTAMPTZ NOT NULL DEFAULT now(),
            updated_at        TIMESTAMPTZ NOT NULL DEFAULT now(),
            CONSTRAINT enrolments_user_course_key UNIQUE (user_id, course_code),
            CONSTRAINT enrolments_role_check CHECK (role IN ('student', 'teacher', 'assistant')),
            CONSTRAINT enrolments_status_check CHECK (status IN ('active', 'suspended')),
            CONSTRAINT enrolments_dates_check CHECK (ends_at >= starts_at)
        )
        SQL,
    ];

    /**
     * Whether create() has been run on this database.
     */
    public static function exists(PDO $pdo): bool
    {
        return $pdo->query(
            "SELECT to_regclass('users') IS NOT NULL AND to_regclass('enrolments') IS NOT NULL",
        )->fetchColumn();
    }

    public static function create(PDO $pdo): void
    {
        // PostgreSQL can roll back CREATE TABLE, so a failure leaves no half-built schema.
        $pdo->beginTransaction();
        try {
            foreach (self::STATEMENTS as $sql) {
                $pdo->exec($sql);
            }
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }
}
