<?php

declare(strict_types=1);

namespace EnrolmentSync\Db;

use EnrolmentSync\Config\DbConfig;
use PDO;
use PDOException;

/**
 * Opens PostgreSQL connections that every part of the app can rely on.
 */
final class ConnectionFactory
{
    /**
     * @throws PDOException if the database can't be reached or rejects the login
     */
    public static function create(DbConfig $config): PDO
    {
        $dsn = sprintf('pgsql:host=%s;port=%d;dbname=%s', $config->host, $config->port, $config->name);

        $pdo = new PDO($dsn, $config->user, $config->password, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);

        // TIMESTAMPTZ values are read and written as UTC, whatever the server's default.
        $pdo->exec("SET TIME ZONE 'UTC'");

        return $pdo;
    }
}
