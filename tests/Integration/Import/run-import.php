<?php

declare(strict_types=1);

// Runs one import in a process of its own, for the concurrency tests:
//     php run-import.php <csv file>
// Prints the counts by action as JSON.

use EnrolmentSync\Config\DbConfig;
use EnrolmentSync\Db\ConnectionFactory;
use EnrolmentSync\Import\Applier;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

$pdo = ConnectionFactory::create(DbConfig::fromEnvironment(getenv()));
echo json_encode((new Applier($pdo))->apply($argv[1])->counts), "\n";
