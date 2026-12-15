-- Postgres runs this once, when the dbdata volume is first created.
-- phpunit.xml points DB_NAME at this database, so tests never touch the data in "sync".
CREATE DATABASE sync_test;
