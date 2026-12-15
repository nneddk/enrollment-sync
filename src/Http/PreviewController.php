<?php

declare(strict_types=1);

namespace EnrolmentSync\Http;

use Closure;
use EnrolmentSync\Csv\CsvException;
use EnrolmentSync\Csv\CsvReader;
use EnrolmentSync\Import\DiffPlanner;
use PDO;
use RuntimeException;
use Throwable;

/**
 * The preview endpoints: upload and preview a file, page through its rows, apply it, and download
 * the rows it doesn't apply.
 */
final class PreviewController
{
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
}
