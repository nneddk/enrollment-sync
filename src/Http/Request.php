<?php

declare(strict_types=1);

namespace EnrolmentSync\Http;

/**
 * An HTTP request, built from PHP's globals once, in the front controller, so nothing else reads them.
 */
final readonly class Request
{
    /**
     * @param string $path the URL path, without the query string
     * @param array<string, string> $query
     * @param array<string, UploadedFile> $files by form field name
     */
    public function __construct(
        public string $method,
        public string $path,
        public array $query = [],
        public string $body = '',
        public array $files = [],
    ) {
    }

    public static function fromGlobals(): self
    {
        $files = [];
        foreach ($_FILES as $field => $file) {
            // Only single files: a field sent as an array (name="file[]") is ignored.
            if (is_string($file['tmp_name'] ?? null) && is_string($file['name'] ?? null)) {
                $files[$field] = new UploadedFile($file['tmp_name'], $file['name'], (int) $file['error']);
            }
        }
        // PHP doesn't keep the body of a multipart form, only the files and fields it holds.
        $contentType = $_SERVER['CONTENT_TYPE'] ?? '';
        $body = str_starts_with($contentType, 'multipart/form-data') ? '' : file_get_contents('php://input');

        return new self(
            $_SERVER['REQUEST_METHOD'] ?? 'GET',
            parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/',
            array_filter($_GET, is_string(...)),
            $body === false ? '' : $body,
            $files,
        );
    }
}
