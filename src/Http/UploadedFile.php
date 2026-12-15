<?php

declare(strict_types=1);

namespace EnrolmentSync\Http;

/**
 * A file sent in a multipart form, as PHP received it.
 */
final readonly class UploadedFile
{
    /**
     * @param string $path where PHP stored the upload
     * @param string $name the file name the client sent
     * @param int $error one of PHP's UPLOAD_ERR_* codes
     */
    public function __construct(
        public string $path,
        public string $name,
        public int $error,
    ) {
    }
}
