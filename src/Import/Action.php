<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

/**
 * The brief's actions, as they appear in the JSON output.
 */
enum Action: string
{
    case Create = 'create';
    case Update = 'update';
    case Unchanged = 'unchanged';
    case Skip = 'skip';
    case Conflict = 'conflict';
}
