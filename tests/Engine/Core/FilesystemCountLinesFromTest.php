<?php
declare(strict_types=1);

namespace Tests\Engine\Core;

use Engine\Atomic\Core\Filesystem;
use PHPUnit\Framework\TestCase;

final class FilesystemCountLinesFromTest extends TestCase
{
    private string $file;

    protected function setUp(): void
    {
        $this->file = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'atomic_count_lines_from_' . getmypid() . '.log';
        file_put_contents($this->file, "one\ntwo\n");
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
    }

    public function test_counts_only_lines_after_offset(): void
    {
        $size = filesize($this->file);
        file_put_contents($this->file, "three\nfour\n", FILE_APPEND);

        self::assertSame(2, Filesystem::instance()->count_lines_from($this->file, $size));
    }

    public function test_skips_continuation_of_unterminated_previous_line(): void
    {
        file_put_contents($this->file, 'partial');
        $size = filesize($this->file);
        file_put_contents($this->file, " finish\nnext\n", FILE_APPEND);

        self::assertSame(1, Filesystem::instance()->count_lines_from($this->file, $size));
    }

    public function test_tiny_chunk_size_spans_boundaries(): void
    {
        $size = filesize($this->file);
        file_put_contents($this->file, "three\nfour\nfive\n", FILE_APPEND);

        self::assertSame(3, Filesystem::instance()->count_lines_from($this->file, $size, 1));
    }

    public function test_offset_zero_counts_whole_file(): void
    {
        self::assertSame(2, Filesystem::instance()->count_lines_from($this->file, 0));
    }
}
