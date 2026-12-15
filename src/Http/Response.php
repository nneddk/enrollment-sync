<?php

declare(strict_types=1);

namespace EnrolmentSync\Http;

use Closure;

/**
 * An HTTP response. Its body is a string, or a function that streams it, for bodies too large to
 * hold in memory.
 */
final readonly class Response
{
    /**
     * @param array<string, string> $headers
     * @param string|Closure(resource): void $body a function is given the stream to write to
     */
    public function __construct(
        public int $status,
        public array $headers,
        public string|Closure $body,
    ) {
    }

    /**
     * @param array<string, string> $headers
     */
    public static function json(mixed $data, int $status = 200, array $headers = []): self
    {
        return new self(
            $status,
            ['Content-Type' => 'application/json'] + $headers,
            json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        );
    }

    /**
     * Every error the API returns has this shape: {"error": "A sentence for the user."}
     *
     * @param array<string, string> $headers
     */
    public static function error(int $status, string $message, array $headers = []): self
    {
        return self::json(['error' => $message], $status, $headers);
    }

    public function send(): void
    {
        http_response_code($this->status);
        foreach ($this->headers as $name => $value) {
            header("{$name}: {$value}");
        }
        $output = fopen('php://output', 'wb');
        if (is_string($this->body)) {
            fwrite($output, $this->body);
        } else {
            ($this->body)($output);
        }
        fclose($output);
    }
}
