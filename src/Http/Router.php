<?php

declare(strict_types=1);

namespace EnrolmentSync\Http;

use Closure;

/**
 * Matches a request's method and path to a handler. A "{name}" in a route's path matches one path
 * segment, and is passed to the handler as the argument with that name.
 */
final class Router
{
    /** @var list<array{string, string, Closure}> method, path regex, handler */
    private array $routes = [];

    /**
     * @param Closure(Request, string...): Response $handler
     */
    public function add(string $method, string $path, Closure $handler): void
    {
        $regex = preg_replace('/\\\\\{(\w+)\\\\\}/', '(?<$1>[^/]+)', preg_quote($path, '#'));
        $this->routes[] = [$method, "#^{$regex}$#", $handler];
    }

    /**
     * @throws HttpException 404 if no route has the path, 405 if none has it with this method
     */
    public function dispatch(Request $request): Response
    {
        $allowed = [];
        foreach ($this->routes as [$method, $regex, $handler]) {
            if (preg_match($regex, $request->path, $matches) !== 1) {
                continue;
            }
            if ($method !== $request->method) {
                $allowed[] = $method;
                continue;
            }

            return $handler($request, ...array_filter($matches, is_string(...), ARRAY_FILTER_USE_KEY));
        }
        if ($allowed !== []) {
            throw new HttpException(405, 'Method not allowed.', ['Allow' => implode(', ', $allowed)]);
        }

        throw new HttpException(404, 'Not found.');
    }
}
