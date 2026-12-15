<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

/**
 * The brief's reason codes, as they appear in the JSON output.
 */
enum Reason: string
{
    case InvalidEmail = 'invalid_email';
    case MissingField = 'missing_field';
    case BadDate = 'bad_date';
    case EndsBeforeStart = 'ends_before_start';
}
