<?php

declare(strict_types=1);

namespace EnrolmentSync\Csv;

use RuntimeException;

/**
 * A CSV file can't be read, or its header makes the whole file unusable.
 */
final class CsvException extends RuntimeException
{
}
