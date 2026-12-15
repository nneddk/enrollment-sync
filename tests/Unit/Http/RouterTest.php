<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit\Http;

use EnrolmentSync\Http\HttpException;
use EnrolmentSync\Http\Request;
use EnrolmentSync\Http\Response;
use EnrolmentSync\Http\Router;
use PHPUnit\Framework\TestCase;

final class RouterTest extends TestCase
{
    private Router $router;

    protected function setUp(): void
    {
        $this->router = new Router();
        $this->router->add('POST', '/api/previews', fn (Request $r) => Response::json('create'));
        $this->router->add(
            'GET',
            '/api/previews/{id}/rows',
            fn (Request $r, string $id) => Response::json("rows of {$id}"),
        );
        $this->router->add(
            'POST',
            '/api/previews/{id}/apply',
            fn (Request $r, string $id) => Response::json("apply {$id}"),
        );
    }

    public function testCallsTheHandlerForTheMethodAndPath(): void
    {
        $response = $this->router->dispatch(new Request('POST', '/api/previews'));

        self::assertSame('"create"', $response->body);
    }

    public function testPassesPathSegmentsToTheHandlerByName(): void
    {
        $response = $this->router->dispatch(new Request('GET', '/api/previews/abc123/rows'));

        self::assertSame('"rows of abc123"', $response->body);
    }

    public function testAPlaceholderMatchesOneSegmentOnly(): void
    {
        $this->expectException(HttpException::class);
        $this->expectExceptionMessageIsOrContains('Not found.');

        $this->router->dispatch(new Request('GET', '/api/previews/../../etc/rows'));
    }

    public function testRefusesAnUnknownPath(): void
    {
        try {
            $this->router->dispatch(new Request('GET', '/api/previews/abc/rows/extra'));
            self::fail('No exception was thrown.');
        } catch (HttpException $e) {
            self::assertSame(404, $e->status);
        }
    }

    public function testRefusesAKnownPathWithAnotherMethodAndSaysWhichAreAllowed(): void
    {
        try {
            $this->router->dispatch(new Request('GET', '/api/previews'));
            self::fail('No exception was thrown.');
        } catch (HttpException $e) {
            self::assertSame(405, $e->status);
            self::assertSame(['Allow' => 'POST'], $e->headers);
        }
    }

    public function testTreatsOtherCharactersInAPathLiterally(): void
    {
        $this->router->add('GET', '/api/previews/{id}/rejects.csv', fn (Request $r, string $id) => Response::json($id));

        self::assertSame('"abc"', $this->router->dispatch(new Request('GET', '/api/previews/abc/rejects.csv'))->body);
        $this->expectException(HttpException::class);
        $this->router->dispatch(new Request('GET', '/api/previews/abc/rejectsXcsv'));
    }
}
