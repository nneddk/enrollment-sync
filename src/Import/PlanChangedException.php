<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

use RuntimeException;

/**
 * Apply was given the plan hash of a preview, and the plan is no longer the same (D20).
 */
final class PlanChangedException extends RuntimeException
{
}
