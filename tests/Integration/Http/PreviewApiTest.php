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
use EnrolmentSync\Import\Applier;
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

    public function testListsTheFirstPageOfRows(): void
    {
        $id = $this->json($this->upload(self::SAMPLE))['id'];

        $page = $this->json($this->get("/api/previews/{$id}/rows"));

        self::assertSame(range(1, 36), array_column($page['rows'], 'line'));
        self::assertSame(['page' => 1, 'pageSize' => 50, 'total' => 36, 'pages' => 1], array_slice($page, 1));
        self::assertSame(
            ['line' => 1, 'action' => 'create', 'reason' => 'ok', 'problems' => [], 'changedFields' => []],
            array_slice($page['rows'][0], 0, 5),
        );
    }

    public function testFiltersRowsByAction(): void
    {
        $id = $this->json($this->upload(self::SAMPLE))['id'];

        $page = $this->json($this->get("/api/previews/{$id}/rows?action=skip"));

        self::assertSame([5, 10], array_column($page['rows'], 'line'));
        self::assertSame(2, $page['total']);
    }

    public function testFiltersRowsByReason(): void
    {
        $id = $this->json($this->upload(self::SAMPLE))['id'];

        $page = $this->json($this->get("/api/previews/{$id}/rows?action=&reason=role_conflict_in_file&page="));

        self::assertSame([15, 16], array_column($page['rows'], 'line'));
    }

    public function testFiltersRowsByActionAndReason(): void
    {
        $id = $this->json($this->upload(self::SAMPLE))['id'];

        $page = $this->json($this->get("/api/previews/{$id}/rows?action=skip&reason=role_conflict_in_file"));

        self::assertSame([], $page['rows']);
        self::assertSame(['total' => 0, 'pages' => 1], array_slice($page, 3));
    }

    public function testPagesThroughTheRows(): void
    {
        $rows = [];
        for ($i = 1; $i <= 120; $i++) {
            $rows[] = "user{$i}@example.com,Ana,Lee,CS101,student,2026-03-02,2026-11-02,active,2026-02-02";
        }
        $id = $this->json($this->upload($this->csv(...$rows)))['id'];

        $third = $this->json($this->get("/api/previews/{$id}/rows?page=3"));
        $fourth = $this->json($this->get("/api/previews/{$id}/rows?page=4"));

        self::assertSame(range(101, 120), array_column($third['rows'], 'line'));
        self::assertSame(['page' => 3, 'pageSize' => 50, 'total' => 120, 'pages' => 3], array_slice($third, 1));
        self::assertSame([], $fourth['rows']);
    }

    public function testShowsTheFieldsAnUpdateChanges(): void
    {
        (new Applier($this->pdo))->apply(self::SAMPLE);
        // Sample row 1, as a teacher and suspended.
        $id = $this->json($this->upload($this->csv(
            'User1@example.com,Linh,Nakamura,PHY210,teacher,2026-03-11T09:00:00,2026-11-11T17:00:00,suspended,'
            . '2026-02-11T08:00:00',
        )))['id'];

        $row = $this->json($this->get("/api/previews/{$id}/rows"))['rows'][0];

        self::assertSame(['update', ['role', 'status']], [$row['action'], $row['changedFields']]);
    }

    public function testRefusesAnUnknownFilter(): void
    {
        $id = $this->json($this->upload(self::SAMPLE))['id'];

        $action = $this->get("/api/previews/{$id}/rows?action=delete");
        $page = $this->get("/api/previews/{$id}/rows?page=0");

        self::assertSame([400, '{"error":"Unknown action \\"delete\\"."}'], [$action->status, $action->body]);
        self::assertSame(
            [400, '{"error":"page must be a whole number from 1, not \\"0\\"."}'],
            [$page->status, $page->body],
        );
    }

    public function testAnUnknownPreviewIsNotFound(): void
    {
        $unknown = $this->get('/api/previews/' . str_repeat('a', 32) . '/rows');
        $badId = $this->get('/api/previews/..%2F..%2Fetc/rows');

        self::assertSame([404, '{"error":"Preview not found."}'], [$unknown->status, $unknown->body]);
        self::assertSame([404, '{"error":"Preview not found."}'], [$badId->status, $badId->body]);
    }

    public function testAppliesAPreview(): void
    {
        $preview = $this->json($this->upload(self::SAMPLE));

        $response = $this->apply($preview['id'], json_encode(['planHash' => $preview['planHash']]));

        self::assertSame(200, $response->status);
        self::assertSame([
            'counts' => ['create' => 32, 'update' => 0, 'unchanged' => 0, 'skip' => 2, 'conflict' => 2],
            'planHash' => $preview['planHash'],
        ], $this->json($response));
        self::assertSame(32, $this->pdo->query('SELECT count(*) FROM enrolments')->fetchColumn());
    }

    public function testRefusesToApplyWhenTheDatabaseChangedSinceThePreview(): void
    {
        $preview = $this->json($this->upload(self::SAMPLE));
        (new Applier($this->pdo))->apply(self::SAMPLE);
        $this->pdo->exec("UPDATE enrolments SET status = 'suspended'");

        $response = $this->apply($preview['id'], json_encode(['planHash' => $preview['planHash']]));

        self::assertSame(409, $response->status);
        self::assertSame(
            '{"error":"The import has changed since it was previewed. Preview the file again before applying it."}',
            $response->body,
        );
        $suspended = $this->pdo->query("SELECT count(*) FROM enrolments WHERE status = 'suspended'")->fetchColumn();
        self::assertSame(32, $suspended);
    }

    public function testRefusesToApplyWithAnotherPlanHash(): void
    {
        $id = $this->json($this->upload(self::SAMPLE))['id'];

        $response = $this->apply($id, json_encode(['planHash' => str_repeat('0', 64)]));

        self::assertSame(409, $response->status);
        self::assertSame(0, $this->pdo->query('SELECT count(*) FROM enrolments')->fetchColumn());
    }

    public function testAsksForThePlanHash(): void
    {
        $id = $this->json($this->upload(self::SAMPLE))['id'];

        foreach (['', 'not json', '{}', '{"planHash":42}', '["abc"]'] as $body) {
            $response = $this->apply($id, $body);
            self::assertSame(400, $response->status, $body);
            self::assertSame(
                '{"error":"Send the plan hash of the preview: {\\"planHash\\": \\"...\\"}."}',
                $response->body,
            );
        }
    }

    public function testCannotApplyAnUnknownPreview(): void
    {
        $response = $this->apply(str_repeat('a', 32), '{"planHash":"abc"}');

        self::assertSame(404, $response->status);
    }

    public function testListsEverySkipAndConflictInRejectsCsv(): void
    {
        $id = $this->json($this->upload(self::SAMPLE))['id'];

        $response = $this->get("/api/previews/{$id}/rejects.csv");

        self::assertSame(200, $response->status);
        self::assertSame([
            'Content-Type' => 'text/csv; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="rejects.csv"',
        ], $response->headers);
        self::assertSame(
            "\xEF\xBB\xBFline,reason,problems,email,first_name,last_name,course_code,role,starts_at,ends_at,status,"
            . "source_updated_at,notes\r\n"
            . '5,invalid_email,"email ""john@example.com@example.com"" is not a valid address",'
            . "john@example.com@example.com,Mei,Doe,MATH200,assistant,2026-03-27T09:00:00,2026-11-27T17:00:00,active,"
            . "2026-02-27T08:00:00,\r\n"
            . '10,missing_field,"last_name is empty",'
            . "user10@example.com,Omar,,BIO150,teacher,2026-03-16T09:00:00,2026-11-16T17:00:00,suspended,"
            . "2026-02-16T08:00:00,\r\n"
            . "15,role_conflict_in_file,,"
            . "user15@example.com,John,Doe,ENG120,assistant,2026-03-14T09:00:00,2026-11-14T17:00:00,suspended,"
            . "2026-02-14T08:00:00,\r\n"
            . "16,role_conflict_in_file,,"
            . "USER15@EXAMPLE.COM,Wiremu,Garcia,ENG120,teacher,2026-03-11T09:00:00,2026-11-11T17:00:00,active,"
            . "2026-02-11T08:00:00,\r\n",
            $this->body($response),
        );
    }

    public function testRejectsCsvKeepsTheFieldsOfARecordWithTheWrongFieldCount(): void
    {
        $id = $this->json($this->upload($this->csv(
            'ana@example.com,Ana,Lee,CS101,student,2026-03-02,2026-11-02,active',
            'ben@example.com,Ben,Hall,CS101,student,2026-03-02,2026-11-02,active,2026-02-02,extra',
        )))['id'];

        $lines = explode("\r\n", $this->body($this->get("/api/previews/{$id}/rejects.csv")));

        self::assertSame(
            '1,missing_field,"Expected 9 fields, found 8; source_updated_at is empty",'
            . 'ana@example.com,Ana,Lee,CS101,student,2026-03-02,2026-11-02,active',
            $lines[1],
        );
        self::assertSame(
            '2,missing_field,"Expected 9 fields, found 10",'
            . 'ben@example.com,Ben,Hall,CS101,student,2026-03-02,2026-11-02,active,2026-02-02,extra',
            $lines[2],
        );
    }

    public function testRejectsCsvOfAnUnknownPreviewIsNotFound(): void
    {
        self::assertSame(404, $this->get('/api/previews/' . str_repeat('b', 32) . '/rejects.csv')->status);
    }

    /**
     * The body of a response, streamed or not.
     */
    private function body(Response $response): string
    {
        if (is_string($response->body)) {
            return $response->body;
        }
        $stream = fopen('php://memory', 'w+');
        ($response->body)($stream);

        return stream_get_contents($stream, offset: 0);
    }

    private function apply(string $id, string $body): Response
    {
        return $this->api->handle(new Request('POST', "/api/previews/{$id}/apply", body: $body));
    }

    private function get(string $url): Response
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        return $this->api->handle(new Request('GET', parse_url($url, PHP_URL_PATH), $query));
    }

    /**
     * A CSV file with the brief's header and these data rows.
     */
    private function csv(string ...$rows): string
    {
        return $this->tempFile(implode("\n", [self::HEADER, ...$rows]) . "\n");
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
