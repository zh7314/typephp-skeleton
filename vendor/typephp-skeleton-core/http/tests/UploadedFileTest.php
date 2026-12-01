<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Http\Tests;

use PHPUnit\Framework\TestCase;
use TypePhpSkeleton\Http\UploadedFile;

final class UploadedFileTest extends TestCase
{
    private string $tmp;

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/tpc-upload-' . bin2hex(random_bytes(6)) . '.bin';
        file_put_contents($this->tmp, 'hello-typephp');
    }

    protected function tearDown(): void
    {
        @unlink($this->tmp);
    }

    public function testFromArrayMapsFields(): void
    {
        $file = UploadedFile::fromArray([
            'name' => 'a.txt',
            'type' => 'text/plain',
            'tmp_name' => $this->tmp,
            'size' => 13,
            'error' => UPLOAD_ERR_OK,
        ]);

        self::assertSame('a.txt', $file->getClientFilename());
        self::assertSame('text/plain', $file->getClientMediaType());
        self::assertSame(13, $file->getSize());
        self::assertSame(UPLOAD_ERR_OK, $file->getError());
        self::assertTrue($file->isValid());
        self::assertSame($this->tmp, $file->getTemporaryPath());
    }

    public function testMissingFileIsInvalid(): void
    {
        $file = UploadedFile::fromArray([]);

        self::assertFalse($file->isValid());
        self::assertSame(UPLOAD_ERR_NO_FILE, $file->getError());
    }

    public function testMediaTypeFallsBackToExtension(): void
    {
        $file = UploadedFile::fromArray(['name' => 'x.png', 'tmp_name' => $this->tmp, 'error' => UPLOAD_ERR_OK]);
        self::assertSame('image/png', $file->getMediaType());
    }

    public function testMoveToCreatesDirectoryAndMovesFile(): void
    {
        $dir = sys_get_temp_dir() . '/tpc-upload-dir-' . bin2hex(random_bytes(4));
        $target = $dir . '/nested/target.bin';
        $file = UploadedFile::fromArray([
            'name' => 'ok.bin',
            'tmp_name' => $this->tmp,
            'error' => UPLOAD_ERR_OK,
            'size' => 13,
        ]);

        $file->moveTo($target);

        self::assertFileExists($target);
        self::assertSame('hello-typephp', (string) file_get_contents($target));
        self::assertFileDoesNotExist($this->tmp);

        @unlink($target);
        @rmdir($dir . '/nested');
        @rmdir($dir);
    }

    public function testMoveToRejectsInvalidUpload(): void
    {
        $file = UploadedFile::fromArray(['name' => 'bad.txt', 'error' => UPLOAD_ERR_NO_FILE]);

        $this->expectException(\RuntimeException::class);
        $file->moveTo(sys_get_temp_dir() . '/never-written.txt');
    }
}
