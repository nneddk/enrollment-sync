<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit\Http;

use Closure;
use EnrolmentSync\Http\Api;
use EnrolmentSync\Http\HttpException;
use EnrolmentSync\Http\Request;
use EnrolmentSync\Http\Response;
use EnrolmentSync\Http\Router;
use PDOException;
use PHPUnit\Framework\TestCase;
use Throwable;

final class ApiTest extends TestCase
{
    /** @var list<Throwable> */
    private array $logged = [];

    public function testReturnsTheHandlersResponse(): void
    {
        $response = $this->api(fn () => Response::json(['ok' => true], 201))->handle(new Request('GET', '/test'));

        self::assertSame(201, $response->status);
        self::assertSame(['Content-Type' => 'application/json'], $response->headers);
        self::assertSame('{"ok":true}', $response->body);
    }

    public function testTurnsAnHttpExceptionIntoAJsonError(): void
    {
        $api = $this->api(fn () => throw new HttpException(422, 'The file has no header row.'));

        $response = $api->handle(new Request('GET', '/test'));

        self::assertSame(422, $response->status);
        self::assertSame('{"error":"The file has no header row."}', $response->body);
        self::assertSame([], $this->logged);
    }

    public function testAnswersAnUnknownPathWithA404(): void
    {
        $response = $this->api(fn () => Response::json(null))->handle(new Request('GET', '/nowhere'));

        self::assertSame(404, $response->status);
        self::assertSame('{"error":"Not found."}', $response->body);
    }

    public function testAnswersAWrongMethodWithA405AndTheAllowedMethods(): void
    {
        $response = $this->api(fn () => Response::json(null))->handle(new Request('DELETE', '/test'));

        self::assertSame(405, $response->status);
        self::assertSame('GET', $response->headers['Allow']);
    }

    public function testLogsAnUnexpectedErrorAndShowsTheClientNoDetails(): void
    {
        $error = new PDOException('connection to server at "db" failed for user "sync"');
        $api = $this->api(fn () => throw $error);

        $response = $api->handle(new Request('GET', '/test'));

        self::assertSame(500, $response->status);
        self::assertSame('{"error":"Something went wrong on the server."}', $response->body);
        self::assertSame([$error], $this->logged);
    }

    private function api(Closure $handler): Api
    {
        $router = new Router();
        $router->add('GET', '/test', $handler);

        return new Api($router, function (Throwable $e): void {
            $this->logged[] = $e;
        });
    }
}
