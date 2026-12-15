<?php

declare(strict_types=1);

namespace EnrolmentSync\Http;

use Closure;
use PDO;
use Throwable;

/**
 * Handles a request and turns every error into a JSON response. An unexpected error is logged on
 * the server, and the client gets a general message: no stack trace, no database details.
 */
final class Api
{
    /**
     * @param Closure(Throwable): void|null $log defaults to PHP's error log
     */
    public function __construct(
        private Router $router,
        private ?Closure $log = null,
    ) {
    }

    /**
     * The API with its routes.
     *
     * @param Closure(): PDO $connect opens a database connection, for the requests that need one
     * @param Closure(Throwable): void|null $log
     */
    public static function create(PreviewStore $store, Closure $connect, ?Closure $log = null): self
    {
        $previews = new PreviewController($store, $connect);
        $router = new Router();
        $router->add('POST', '/api/previews', $previews->create(...));
        $router->add('GET', '/api/previews/{id}/rows', $previews->rows(...));
        $router->add('POST', '/api/previews/{id}/apply', $previews->apply(...));
        $router->add('GET', '/api/previews/{id}/rejects.csv', $previews->rejects(...));

        return new self($router, $log);
    }

    public function handle(Request $request): Response
    {
        try {
            return $this->router->dispatch($request);
        } catch (HttpException $e) {
            return Response::error($e->status, $e->getMessage(), $e->headers);
        } catch (Throwable $e) {
            ($this->log ?? static fn (Throwable $e) => error_log((string) $e))($e);

            return Response::error(500, 'Something went wrong on the server.');
        }
    }
}
