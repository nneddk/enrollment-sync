<?php

declare(strict_types=1);

namespace EnrolmentSync\Http;

use BackedEnum;
use Closure;
use EnrolmentSync\Csv\CsvException;
use EnrolmentSync\Csv\CsvReader;
use EnrolmentSync\Import\Action;
use EnrolmentSync\Import\Applier;
use EnrolmentSync\Import\DiffPlanner;
use EnrolmentSync\Import\PlanChangedException;
use EnrolmentSync\Import\Reason;
use PDO;
use RuntimeException;
use Throwable;

/**
 * The preview endpoints: upload and preview a file, page through its rows, apply it, and download
 * the rows it doesn't apply.
 */
final class PreviewController
{
    private const PAGE_SIZE = 50;

    /**
     * @param Closure(): PDO $connect opens a database connection, for the requests that need one
     */
    public function __construct(
        private PreviewStore $store,
        private Closure $connect,
    ) {
    }

    /**
     * POST /api/previews, with the CSV file in the form field "file". Plans the file without
     * writing to the database, and stores the result for the other endpoints.
     */
    public function create(Request $request): Response
    {
        $file = $request->files['file'] ?? null;
        match ($file?->error) {
            UPLOAD_ERR_OK => null,
            null, UPLOAD_ERR_NO_FILE => throw new HttpException(400, 'Choose a CSV file to upload.'),
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => throw new HttpException(
                413,
                'The file is larger than the upload limit of ' . ini_get('upload_max_filesize') . 'B.',
            ),
            UPLOAD_ERR_PARTIAL => throw new HttpException(400, "The upload didn't finish. Try again."),
            default => throw new RuntimeException("The upload failed with PHP error code {$file->error}."),
        };
        // Some browsers send the whole path of the file on the user's computer.
        $fileName = basename(str_replace('\\', '/', $file->name));

        $id = $this->store->create();
        try {
            $path = $this->store->path($id, PreviewStore::UPLOAD);
            rename($file->path, $path);
            try {
                CsvReader::open($path);
            } catch (CsvException $e) {
                // The message names the stored file; the user knows it by the name they uploaded.
                throw new HttpException(422, str_replace($path, $fileName, $e->getMessage()));
            }

            $rows = new PreviewRows($this->store->path($id, PreviewStore::ROWS));
            try {
                $planHash = (new DiffPlanner(($this->connect)()))->planReadOnly($path, $rows);
            } finally {
                $rows->close();
            }
            $meta = [
                'id' => $id,
                'fileName' => $fileName,
                'planHash' => $planHash,
                'total' => array_sum($rows->actions),
                'counts' => $rows->actions,
                'reasons' => $rows->reasons,
            ];
            $this->store->writeMeta($id, $meta);
        } catch (Throwable $e) {
            $this->store->delete($id);
            throw $e;
        }

        return Response::json($meta, 201);
    }

    /**
     * GET /api/previews/{id}/rows?action=&reason=&page=: one page of the preview's rows, in file
     * order. An empty or missing filter matches every row.
     */
    public function rows(Request $request, string $id): Response
    {
        $this->store->readMeta($id);
        $action = self::filter($request, 'action', Action::class);
        $reason = self::filter($request, 'reason', Reason::class);
        $page = $request->query['page'] ?? '';
        $page = $page === '' ? '1' : $page;
        if (preg_match('/^[1-9][0-9]{0,8}\z/', $page) !== 1) {
            throw new HttpException(400, "page must be a whole number from 1, not \"{$page}\".");
        }
        $page = (int) $page;

        // The rows are read one at a time, and only the page asked for is kept.
        $first = ($page - 1) * self::PAGE_SIZE;
        $rows = [];
        $total = 0;
        foreach (PreviewRows::read($this->store->path($id, PreviewStore::ROWS)) as $row) {
            if (($action !== null && $row['action'] !== $action) || ($reason !== null && $row['reason'] !== $reason)) {
                continue;
            }
            if ($total >= $first && count($rows) < self::PAGE_SIZE) {
                $rows[] = $row;
            }
            $total++;
        }

        return Response::json([
            'rows' => $rows,
            'page' => $page,
            'pageSize' => self::PAGE_SIZE,
            'total' => $total,
            'pages' => max(1, (int) ceil($total / self::PAGE_SIZE)),
        ]);
    }

    /**
     * POST /api/previews/{id}/apply, with the preview's plan hash: {"planHash": "..."}. Applies the
     * stored file, unless its plan is no longer the one the user saw (D20).
     */
    public function apply(Request $request, string $id): Response
    {
        $this->store->readMeta($id);
        $body = json_decode($request->body, true);
        $planHash = is_array($body) ? $body['planHash'] ?? null : null;
        if (!is_string($planHash) || $planHash === '') {
            throw new HttpException(400, 'Send the plan hash of the preview: {"planHash": "..."}.');
        }

        try {
            $path = $this->store->path($id, PreviewStore::UPLOAD);
            $result = (new Applier(($this->connect)()))->apply($path, $planHash);
        } catch (PlanChangedException $e) {
            throw new HttpException(409, $e->getMessage());
        }

        return Response::json(['counts' => $result->counts, 'planHash' => $result->planHash]);
    }

    /**
     * GET /api/previews/{id}/rejects.csv: every row the import doesn't apply, all skips and
     * conflicts (D19). Each has line, reason and problems, then its fields exactly as uploaded,
     * so the file can be corrected and imported again: the importer ignores the extra columns.
     */
    public function rejects(Request $request, string $id): Response
    {
        $this->store->readMeta($id);
        $reader = CsvReader::open($this->store->path($id, PreviewStore::UPLOAD));
        $rowsPath = $this->store->path($id, PreviewStore::ROWS);

        return new Response(
            200,
            [
                'Content-Type' => 'text/csv; charset=utf-8',
                'Content-Disposition' => 'attachment; filename="rejects.csv"',
            ],
            static function ($output) use ($reader, $rowsPath): void {
                $write = static fn (array $fields) => fputcsv($output, $fields, ',', '"', '', "\r\n");
                // A byte-order mark, so spreadsheet programs read the file as UTF-8.
                fwrite($output, "\xEF\xBB\xBF");
                // The three new columns come first: a record with too many or too few fields
                // can't push them out of place.
                $write(['line', 'reason', 'problems', ...$reader->columns]);

                // The stored file and its rows have one entry per record, in the same order.
                $rows = PreviewRows::read($rowsPath);
                foreach ($reader->records() as $record) {
                    $row = $rows->current();
                    $rows->next();
                    if ($row['line'] !== $record->line) {
                        throw new RuntimeException("Preview rows out of step with the file at line {$record->line}.");
                    }
                    if (in_array($row['action'], [Action::Skip->value, Action::Conflict->value], true)) {
                        $write([$row['line'], $row['reason'], implode('; ', $row['problems']), ...$record->raw]);
                    }
                }
            },
        );
    }

    /**
     * @param class-string<BackedEnum> $enum the values the filter accepts
     * @throws HttpException 400 if the value isn't one of them
     */
    private static function filter(Request $request, string $name, string $enum): ?string
    {
        $value = $request->query[$name] ?? '';
        if ($value === '') {
            return null;
        }
        if ($enum::tryFrom($value) === null) {
            throw new HttpException(400, "Unknown {$name} \"{$value}\".");
        }

        return $value;
    }
}
