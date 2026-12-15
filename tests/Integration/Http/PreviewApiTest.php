<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Integration\Http;

use EnrolmentSync\Config\DbConfig;
use EnrolmentSync\Db\ConnectionFactory;
use EnrolmentSync\Db\Schema;
use EnrolmentSync\Http\Api;
use EnrolmentSync\Http\PreviewStore;
use EnrolmentSync\Http\Request;
use EnrolmentSync\Http\Response;
use EnrolmentSync\Http\UploadedFile;
use EnrolmentSync\Import\DiffPlanner;
use EnrolmentSync\Import\PlannedRow;
use EnrolmentSync\Import\PlanSink;
use PDO;
use PHPUnit\Framework\TestCase;
use Throwable;

final class PreviewApiTest extends TestCase
{
    private const SAMPLE = __DIR__ . '/../../../sample/enrolments_sample.csv';

    private const HEADER = 'email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at';

    private PDO $pdo;

    private string $storage;

    /** Where tests put files to upload, apart from the storage folder */
    private string $uploads;

    private Api $api;

    /** @var list<Throwable> errors the API logged */
    private array $logged = [];

    protected function setUp(): void
    {
        $this->pdo = ConnectionFactory::create(DbConfig::fromEnvironment(getenv()));
        Schema::create($this->pdo);
        $this->pdo->exec('TRUNCATE enrolments, users RESTART IDENTITY');
        $this->storage = sys_get_temp_dir() . '/previews-' . bin2hex(random_bytes(4));
        $this->uploads = sys_get_temp_dir() . '/uploads-' . bin2hex(random_bytes(4));
        mkdir($this->uploads);
        $this->api = Api::create(
            new PreviewStore($this->storage),
            fn () => $this->pdo,
            function (Throwable $e): void {
                $this->logged[] = $e;
            },
        );
    }

    protected function tearDown(): void
    {
        foreach (glob("{$this->storage}/*/*") as $file) {
            unlink($file);
        }
        foreach (glob("{$this->storage}/*") as $folder) {
            rmdir($folder);
        }
        if (is_dir($this->storage)) {
            rmdir($this->storage);
        }
        array_map(unlink(...), glob("{$this->uploads}/*"));
        rmdir($this->uploads);
        self::assertSame([], $this->logged);
    }

    public function testPreviewsAnUploadedFile(): void
    {
        $response = $this->upload(self::SAMPLE, 'enrolments_sample.csv');

        self::assertSame(201, $response->status);
        $preview = $this->json($response);
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $preview['id']);
        self::assertSame([
            'id' => $preview['id'],
            'fileName' => 'enrolments_sample.csv',
            'planHash' => (new DiffPlanner($this->pdo))->plan(self::SAMPLE, $this->nullSink()),
            'total' => 36,
            'counts' => ['create' => 32, 'update' => 0, 'unchanged' => 0, 'skip' => 2, 'conflict' => 2],
            'reasons' => [
                'ok' => 32,
                'invalid_email' => 1,
                'missing_field' => 1,
                'bad_date' => 0,
                'ends_before_start' => 0,
                'duplicate_in_file' => 0,
                'stale_source' => 0,
                'role_conflict_in_file' => 2,
            ],
        ], $preview);
    }

    public function testStoresTheFileAndItsRows(): void
    {
        $id = $this->json($this->upload(self::SAMPLE))['id'];

        self::assertFileEquals(self::SAMPLE, "{$this->storage}/{$id}/upload.csv");
        $rows = file("{$this->storage}/{$id}/rows.jsonl");
        self::assertCount(36, $rows);
        self::assertSame(
            '{"line":5,"action":"skip","reason":"invalid_email",'
            . '"problems":["email \"john@example.com@example.com\" is not a valid address"],"changedFields":[],'
            . '"email":"john@example.com@example.com","firstName":"Mei","lastName":"Doe","courseCode":"MATH200",'
            . '"role":"assistant","status":"active","startsAt":"2026-03-26T20:00:00Z","endsAt":"2026-11-27T04:00:00Z",'
            . '"sourceUpdatedAt":"2026-02-26T19:00:00Z"}' . "\n",
            $rows[4],
        );
    }

    public function testAPreviewWritesNothingToTheDatabase(): void
    {
        $this->upload(self::SAMPLE);

        self::assertSame(0, $this->pdo->query('SELECT count(*) FROM users')->fetchColumn());
        self::assertSame(0, $this->pdo->query('SELECT count(*) FROM enrolments')->fetchColumn());
    }

    public function testKeepsOnlyTheFileNameOfAPath(): void
    {
        $preview = $this->json($this->upload(self::SAMPLE, 'C:\\Users\\mel\\Desktop\\export.csv'));

        self::assertSame('export.csv', $preview['fileName']);
    }

    public function testAsksForAFileWhenNoneWasSent(): void
    {
        $response = $this->api->handle(new Request('POST', '/api/previews'));

        self::assertSame(400, $response->status);
        self::assertSame('{"error":"Choose a CSV file to upload."}', $response->body);
    }

    public function testRefusesAFileOverTheUploadLimit(): void
    {
        $file = new UploadedFile('', 'huge.csv', UPLOAD_ERR_INI_SIZE);

        $response = $this->api->handle(new Request('POST', '/api/previews', files: ['file' => $file]));

        self::assertSame(413, $response->status);
        self::assertStringContainsString('larger than the upload limit', $response->body);
    }

    public function testExplainsAFileWithoutTheRequiredColumnsAndKeepsNothing(): void
    {
        $response = $this->upload($this->tempFile("email,first_name\nana@example.com,Ana\n"));

        self::assertSame(422, $response->status);
        self::assertStringStartsWith('{"error":"Missing required column(s): last_name, course_code', $response->body);
        self::assertSame([], glob("{$this->storage}/*"));
    }

    public function testNamesTheUploadedFileInsteadOfTheStoredOne(): void
    {
        $response = $this->upload($this->tempFile(''), 'empty.csv');

        self::assertSame(422, $response->status);
        self::assertSame('{"error":"The file has no header row: empty.csv"}', $response->body);
    }

    /**
     * Sends a copy of the file, as PHP would after receiving an upload.
     */
    private function upload(string $path, string $name = 'enrolments.csv'): Response
    {
        $copy = $this->tempFile(file_get_contents($path));

        return $this->api->handle(new Request(
            'POST',
            '/api/previews',
            files: ['file' => new UploadedFile($copy, $name, UPLOAD_ERR_OK)],
        ));
    }

    /**
     * @return array<string, mixed>
     */
    private function json(Response $response): array
    {
        return json_decode($response->body, true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * A file in the uploads folder, which tearDown() empties.
     */
    private function tempFile(string $contents): string
    {
        $path = tempnam($this->uploads, 'upload');
        file_put_contents($path, $contents);

        return $path;
    }

    private function nullSink(): PlanSink
    {
        return new class implements PlanSink {
            public function add(PlannedRow $row): void
            {
            }
        };
    }
}
