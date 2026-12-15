<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Integration\Http;

use EnrolmentSync\Config\DbConfig;
use EnrolmentSync\Db\ConnectionFactory;
use EnrolmentSync\Db\Schema;
use EnrolmentSync\Http\PreviewStore;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * public/index.php under PHP's built-in server, as docker-compose.yml runs it: a real upload,
 * request body and response, end to end.
 */
final class BuiltInServerTest extends TestCase
{
    private const ROOT = __DIR__ . '/../../..';

    private PDO $pdo;

    /** @var resource */
    private $server;

    private string $url;

    /** A folder of the test's own, so the test needs no write access to the repository. */
    private string $previewDir;

    /** @var list<string> previews to delete after the test */
    private array $previews = [];

    protected function setUp(): void
    {
        $this->pdo = ConnectionFactory::create(DbConfig::fromEnvironment(getenv()));
        Schema::create($this->pdo);
        $this->pdo->exec('TRUNCATE enrolments, users RESTART IDENTITY');

        // A free port: the system picks one for a socket that is closed straight away.
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $address = stream_socket_get_name($socket, false);
        fclose($socket);
        $this->url = "http://{$address}";
        $this->previewDir = sys_get_temp_dir() . '/previews-' . bin2hex(random_bytes(8));

        $this->server = proc_open(
            [PHP_BINARY, '-d', 'display_errors=0', '-S', $address, self::ROOT . '/public/index.php'],
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            null,
            [...getenv(), 'PREVIEW_DIR' => $this->previewDir],
        );
        $this->waitForServer($address);
    }

    protected function tearDown(): void
    {
        proc_terminate($this->server);
        proc_close($this->server);
        $store = new PreviewStore($this->previewDir);
        foreach ($this->previews as $id) {
            $store->delete($id);
        }
        if (is_dir($this->previewDir)) {
            rmdir($this->previewDir);
        }
    }

    public function testPreviewsAppliesAndDownloadsRejectsOverHttp(): void
    {
        [$status, $headers, $body] = $this->request('POST', '/api/previews', ...$this->multipart(
            'file',
            'enrolments_sample.csv',
            file_get_contents(self::ROOT . '/sample/enrolments_sample.csv'),
        ));
        self::assertSame(201, $status, $body);
        self::assertContains('Content-Type: application/json', $headers);
        $preview = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
        $this->previews[] = $preview['id'];
        self::assertSame('enrolments_sample.csv', $preview['fileName']);
        self::assertSame(36, $preview['total']);

        [$status, , $body] = $this->request('GET', "/api/previews/{$preview['id']}/rows?action=conflict");
        self::assertSame(200, $status);
        self::assertSame([15, 16], array_column(json_decode($body, true)['rows'], 'line'));

        [$status, $headers, $body] = $this->request('GET', "/api/previews/{$preview['id']}/rejects.csv");
        self::assertSame(200, $status);
        self::assertContains('Content-Disposition: attachment; filename="rejects.csv"', $headers);
        self::assertCount(6, explode("\r\n", $body)); // header, 4 rows, and the empty string after the last

        [$status, , $body] = $this->request(
            'POST',
            "/api/previews/{$preview['id']}/apply",
            json_encode(['planHash' => $preview['planHash']]),
            'application/json',
        );
        self::assertSame(200, $status, $body);
        self::assertSame(32, json_decode($body, true)['counts']['create']);
        self::assertSame(32, $this->pdo->query('SELECT count(*) FROM enrolments')->fetchColumn());
    }

    public function testAnswersAnUnknownPathWithAJsonError(): void
    {
        [$status, $headers, $body] = $this->request('GET', '/api/nothing-here');

        self::assertSame(404, $status);
        self::assertContains('Content-Type: application/json', $headers);
        self::assertSame('{"error":"Not found."}', $body);
    }

    /**
     * @return array{int, list<string>, string} the status, the headers and the body
     */
    private function request(string $method, string $path, string $body = '', string $contentType = ''): array
    {
        $context = stream_context_create(['http' => [
            'method' => $method,
            'header' => $contentType === '' ? '' : "Content-Type: {$contentType}",
            'content' => $body,
            'ignore_errors' => true, // return the body of an error response too
        ]]);
        $responseBody = file_get_contents($this->url . $path, false, $context);
        $headers = http_get_last_response_headers();
        preg_match('/^HTTP\/\S+ (\d{3})/', $headers[0], $match);

        return [(int) $match[1], $headers, $responseBody];
    }

    /**
     * A multipart form body with one file, and its content type.
     *
     * @return array{string, string}
     */
    private function multipart(string $field, string $fileName, string $contents): array
    {
        $boundary = bin2hex(random_bytes(8));
        $body = "--{$boundary}\r\n"
            . "Content-Disposition: form-data; name=\"{$field}\"; filename=\"{$fileName}\"\r\n"
            . "Content-Type: text/csv\r\n\r\n"
            . $contents . "\r\n"
            . "--{$boundary}--\r\n";

        return [$body, "multipart/form-data; boundary={$boundary}"];
    }

    private function waitForServer(string $address): void
    {
        for ($i = 0; $i < 50; $i++) {
            $connection = @stream_socket_client("tcp://{$address}", timeout: 0.1);
            if ($connection !== false) {
                fclose($connection);

                return;
            }
            usleep(100_000);
        }

        throw new RuntimeException("The built-in server didn't start on {$address}.");
    }
}
