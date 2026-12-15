<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit\Http;

use EnrolmentSync\Http\HttpException;
use EnrolmentSync\Http\PreviewStore;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PreviewStoreTest extends TestCase
{
    private string $directory;

    private PreviewStore $store;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/previews-' . bin2hex(random_bytes(4));
        $this->store = new PreviewStore($this->directory);
    }

    protected function tearDown(): void
    {
        foreach (glob("{$this->directory}/*/*") as $file) {
            unlink($file);
        }
        foreach (glob("{$this->directory}/*") as $folder) {
            rmdir($folder);
        }
        if (is_dir($this->directory)) {
            rmdir($this->directory);
        }
    }

    public function testCreatesAFolderWithARandomId(): void
    {
        $first = $this->store->create();
        $second = $this->store->create();

        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $first);
        self::assertNotSame($first, $second);
        self::assertDirectoryExists("{$this->directory}/{$first}");
    }

    public function testGivesThePathOfAPreviewsFile(): void
    {
        $id = $this->store->create();

        self::assertSame("{$this->directory}/{$id}/upload.csv", $this->store->path($id, PreviewStore::UPLOAD));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function badIds(): array
    {
        return [
            'path traversal' => ['../../../etc'],
            'dots' => ['..'],
            'upper case' => [str_repeat('A', 32)],
            'too short' => [str_repeat('a', 31)],
            'too long' => [str_repeat('a', 33)],
            'not hex' => [str_repeat('g', 32)],
            'trailing newline' => [str_repeat('a', 32) . "\n"],
            'empty' => [''],
        ];
    }

    #[DataProvider('badIds')]
    public function testRefusesAnIdItCouldNotHaveMade(string $id): void
    {
        try {
            $this->store->path($id, PreviewStore::UPLOAD);
            self::fail('No exception was thrown.');
        } catch (HttpException $e) {
            self::assertSame(404, $e->status);
            self::assertSame('Preview not found.', $e->getMessage());
        }
    }

    public function testReadsTheMetadataItWrote(): void
    {
        $id = $this->store->create();

        $this->store->writeMeta($id, ['fileName' => 'Zoë.csv', 'total' => 36]);

        self::assertSame(['fileName' => 'Zoë.csv', 'total' => 36], $this->store->readMeta($id));
    }

    public function testAPreviewWithoutMetadataIsNotFound(): void
    {
        $id = $this->store->create();

        $this->expectException(HttpException::class);
        $this->expectExceptionMessageIsOrContains('Preview not found.');

        $this->store->readMeta($id);
    }

    public function testDeletesAPreviewAndItsFiles(): void
    {
        $id = $this->store->create();
        file_put_contents($this->store->path($id, PreviewStore::UPLOAD), 'email');
        $this->store->writeMeta($id, []);

        $this->store->delete($id);

        self::assertDirectoryDoesNotExist("{$this->directory}/{$id}");
    }
}
