<?php

declare(strict_types=1);

namespace EnrolmentSync\Http;

use RuntimeException;

/**
 * Keeps each preview in a folder of its own, var/previews/{id}/: the uploaded file, its planned
 * rows as JSON lines, and its metadata. Previews write nothing to the database.
 */
final class PreviewStore
{
    public const UPLOAD = 'upload.csv';
    public const ROWS = 'rows.jsonl';
    private const META = 'meta.json';

    /** What create() makes. Every ID from a client is checked against it before it is used in a path. */
    private const ID_PATTERN = '/^[0-9a-f]{32}\z/'; // \z, not $, which also matches before a final "\n"

    public function __construct(
        private string $directory,
    ) {
    }

    /**
     * Makes the folder of a new preview.
     *
     * @return string its ID: 128 random bits in hex, so IDs can't be guessed
     */
    public function create(): string
    {
        $id = bin2hex(random_bytes(16));
        if (!mkdir("{$this->directory}/{$id}", 0777, true)) {
            throw new RuntimeException("Can't create the preview folder in {$this->directory}.");
        }

        return $id;
    }

    /**
     * The path of one of a preview's files.
     *
     * @throws HttpException 404 if the ID isn't one create() could have made
     */
    public function path(string $id, string $file): string
    {
        // A strict pattern, so an ID such as "../../etc" never reaches the file system.
        if (preg_match(self::ID_PATTERN, $id) !== 1) {
            throw new HttpException(404, 'Preview not found.');
        }

        return "{$this->directory}/{$id}/{$file}";
    }

    /**
     * Written last, so a preview has metadata only once its files are complete.
     *
     * @param array<string, mixed> $meta
     */
    public function writeMeta(string $id, array $meta): void
    {
        $path = $this->path($id, self::META);
        file_put_contents("{$path}.tmp", json_encode($meta, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        rename("{$path}.tmp", $path);
    }

    /**
     * @return array<string, mixed>
     * @throws HttpException 404 if there is no complete preview with this ID
     */
    public function readMeta(string $id): array
    {
        $path = $this->path($id, self::META);
        if (!is_file($path)) {
            throw new HttpException(404, 'Preview not found.');
        }

        return json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
    }

    public function delete(string $id): void
    {
        $folder = dirname($this->path($id, self::META));
        foreach (glob("{$folder}/*") as $file) {
            unlink($file);
        }
        rmdir($folder);
    }
}
