<?php

/**
 * The HTTP API's front controller, for PHP's built-in server:
 *
 *     php -S 0.0.0.0:8080 public/index.php
 *
 * Every request comes here, whatever its path.
 */

declare(strict_types=1);

use EnrolmentSync\Config\DbConfig;
use EnrolmentSync\Db\ConnectionFactory;
use EnrolmentSync\Http\Api;
use EnrolmentSync\Http\PreviewStore;
use EnrolmentSync\Http\Request;

require dirname(__DIR__) . '/vendor/autoload.php';

Api::create(
    new PreviewStore(getenv('PREVIEW_DIR') ?: dirname(__DIR__) . '/var/previews'),
    static fn () => ConnectionFactory::create(DbConfig::fromEnvironment(getenv())),
)->handle(Request::fromGlobals())->send();
