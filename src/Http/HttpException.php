<?php

declare(strict_types=1);

namespace EnrolmentSync\Http;

use RuntimeException;

/**
 * An error the client caused or can act on. Its message is shown to the user as it is.
 */
final class HttpException extends RuntimeException
{
    /**
     * @param array<string, string> $headers
     */
    public function __construct(
        public readonly int $status,
        string $message,
        public readonly array $headers = [],
    ) {
        parent::__construct($message);
    }
}
