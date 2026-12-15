<?php
declare(strict_types=1);

namespace Tests\Engine\Telemetry\Reporters;

use Engine\Atomic\Core\Log;
use Engine\Atomic\Enums\LogLevel;
use Engine\Atomic\Telemetry\Reporters\LogsReporter;
use PHPUnit\Framework\TestCase;

final class LogsReporterTest extends TestCase
{
    private const DATE = '2026-11-20';

    private static string $dir;
    private static int $seq = 0;

    public static function setUpBeforeClass(): void
    {
        self::$dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'atomic_test_logs_reporter_' . getmypid() . DIRECTORY_SEPARATOR;
        if (!is_dir(self::$dir)) {
            mkdir(self::$dir, 0777, true);
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (is_dir(self::$dir)) {
            foreach (glob(self::$dir . '*') ?: [] as $file) {
                if (is_file($file)) {
                    @unlink($file);
                }
            }
            @rmdir(self::$dir);
        }

        $f3 = \Base::instance();
        $f3->set('LOGS', sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'atomic_test_logs' . DIRECTORY_SEPARATOR);
        Log::reset();
        Log::init($f3);
    }

    protected function setUp(): void
    {
        $f3 = \Base::instance();
        $f3->set('LOGS', self::$dir);
        $f3->set('LOG_CHANNELS', [
            'default' => 'atomic',
            'channels' => [
                'atomic' => ['driver' => 'file', 'path' => 'atomic.log', 'level' => 'debug', 'max_days' => 30],
            ],
        ]);
        Log::init($f3);
    }

    private function channel(): string
    {
        $name = 'logs_test_' . (++self::$seq);
        Log::add_channel($name, $name . '.log', LogLevel::DEBUG);

        return $name;
    }

    private function path(string $channel): string
    {
        return self::$dir . $channel . '.' . self::DATE . '.log';
    }

    private function write_lines(string $channel, int $from, int $to): void
    {
        $lines = '';
        for ($i = $from; $i <= $to; $i++) {
            $lines .= sprintf("2026-11-20 12:00:%02d [INFO] line %d\n", $i % 60, $i);
        }
        file_put_contents($this->path($channel), $lines, FILE_APPEND);
    }

    public function test_page_reads_only_requested_slice_and_reports_totals(): void
    {
        $channel = $this->channel();
        $this->write_lines($channel, 1, 520);

        $reporter = new LogsReporter(\Base::instance());
        $first = $reporter->page($channel, self::DATE, 1, 200);
        $third = $reporter->page($channel, self::DATE, 3, 200);
        $beyond = $reporter->page($channel, self::DATE, 4, 200);

        self::assertCount(200, $first['lines']);
        self::assertSame(520, $first['pagination']['total']);
        self::assertSame(3, $first['pagination']['last_page']);
        self::assertStringContainsString('line 520', $first['lines'][0]['message']);

        self::assertCount(120, $third['lines']);
        self::assertStringContainsString('line 120', $third['lines'][0]['message']);

        self::assertSame([], $beyond['lines']);
        self::assertSame(4, $beyond['pagination']['page']);
    }

    public function test_appends_update_counts_incrementally_and_invalidate_cached_pages(): void
    {
        $channel = $this->channel();
        $this->write_lines($channel, 1, 250);
        $reporter = new LogsReporter(\Base::instance());

        $before = $reporter->page($channel, self::DATE, 1, 200);
        self::assertSame(250, $before['pagination']['total']);
        self::assertStringContainsString('line 250', $before['lines'][0]['message']);

        $this->write_lines($channel, 251, 255);

        $after = $reporter->page($channel, self::DATE, 1, 200);
        self::assertSame(255, $after['pagination']['total']);
        self::assertSame(2, $after['pagination']['last_page']);
        self::assertStringContainsString('line 255', $after['lines'][0]['message']);

        $stat = $reporter->stat($channel, self::DATE);
        self::assertSame(255, $stat['count']);

        $channels = $reporter->channels();
        $counts = array_column($channels, 'count', 'name');
        self::assertSame(255, $counts[$channel]);
    }

    public function test_truncated_file_recounts_from_scratch(): void
    {
        $channel = $this->channel();
        $this->write_lines($channel, 1, 250);
        $reporter = new LogsReporter(\Base::instance());
        self::assertSame(250, $reporter->page($channel, self::DATE, 1, 200)['pagination']['total']);

        file_put_contents($this->path($channel), "2026-11-20 12:00:00 [INFO] fresh 1\n2026-11-20 12:00:01 [INFO] fresh 2\n");

        $page = $reporter->page($channel, self::DATE, 1, 200);
        self::assertSame(2, $page['pagination']['total']);
        self::assertCount(2, $page['lines']);
        self::assertStringContainsString('fresh 2', $page['lines'][0]['message']);
    }

    public function test_all_channels_page_skips_exhausted_channels(): void
    {
        $big = $this->channel();
        $small = $this->channel();
        $this->write_lines($big, 1, 250);
        $this->write_lines($small, 1, 5);

        $page = (new LogsReporter(\Base::instance()))->view('all', self::DATE, 2);

        self::assertCount(50, $page->lines);
        self::assertSame(255, $page->total);
        self::assertSame(2, $page->last_page);
    }
}
