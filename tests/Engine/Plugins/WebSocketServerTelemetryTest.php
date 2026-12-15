<?php
declare(strict_types=1);

namespace Tests\Engine\Plugins;

use Engine\Atomic\Core\App;
use Engine\Atomic\Core\ConnectionManager;
use Engine\Atomic\Plugins\WebSockets\RoutedWebSocketServer;
use Engine\Atomic\Plugins\WebSockets\Server;
use Engine\Atomic\Plugins\WebSockets\TelemetryFlusher;
use Engine\Atomic\Telemetry\Stats\StatsConnection;
use Engine\Atomic\Telemetry\Stats\StatsQuery;
use Engine\Atomic\Telemetry\Stats\StatsRecorder;
use Tests\Engine\Telemetry\Support\StatsDbTestCase;

final class TelemetryFlushingWebSocketServer extends RoutedWebSocketServer
{
    protected function init_async_redis(): void
    {
    }

    public function boot_worker(): void
    {
        $this->handle_worker_start();
    }

    public function stop_worker(): void
    {
        $this->handle_worker_stop();
    }
}

final class TestTelemetryFlusher extends TelemetryFlusher
{
    /** @var array<int,array{seconds:int,callback:callable}> */
    public array $timers = [];
    /** @var list<int> */
    public array $removed_timers = [];
    public int $start_calls = 0;
    public int $stop_calls = 0;
    private int $next_timer_id = 1;

    public function start(): void
    {
        $this->start_calls++;
        parent::start();
    }

    public function stop(): void
    {
        $this->stop_calls++;
        parent::stop();
    }

    protected function add_timer(int $seconds, callable $callback): int|false
    {
        $id = $this->next_timer_id++;
        $this->timers[$id] = ['seconds' => $seconds, 'callback' => $callback];

        return $id;
    }

    protected function remove_timer(int $timer_id): void
    {
        $this->removed_timers[] = $timer_id;
    }
}

final class WebSocketServerTelemetryTest extends StatsDbTestCase
{
    private string $temp_backup = '';
    private string $spool_dir = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->temp_backup = (string)App::instance()->get('TEMP');
        $this->spool_dir = \sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'atomic_ws_spool_' . \bin2hex(\random_bytes(4)) . DIRECTORY_SEPARATOR;
        \mkdir($this->spool_dir, 0777, true);
        App::instance()->set('TEMP', $this->spool_dir);
    }

    protected function tearDown(): void
    {
        if ($this->spool_dir !== '') {
            foreach (\glob($this->spool_dir . '*') ?: [] as $file) {
                @\unlink($file);
            }
            @\rmdir($this->spool_dir);
            App::instance()->set('TEMP', $this->temp_backup);
        }
        parent::tearDown();
    }

    public function test_worker_start_registers_periodic_telemetry_flush_timer_once(): void
    {
        $flusher = new TestTelemetryFlusher();
        $server = $this->server($flusher);

        $server->boot_worker();
        $server->boot_worker();

        self::assertSame(2, $flusher->start_calls);
        self::assertCount(1, $flusher->timers);
        $timer = \array_values($flusher->timers)[0];
        self::assertSame(TelemetryFlusher::INTERVAL_SECONDS, $timer['seconds']);
        self::assertSame(60, $timer['seconds']);
    }

    public function test_telemetry_flush_timer_persists_pending_quota_stats(): void
    {
        $flusher = new TestTelemetryFlusher();
        $server = $this->server($flusher);
        $server->boot_worker();

        $recorder = StatsRecorder::instance();
        $recorder->observe_quota_scope('ai:job-1', 'pro');
        $recorder->record('quota.denied', 1, ['scope' => 'ai:job-1', 'reason' => 'insufficient']);
        self::assertTrue($recorder->has_pending());

        $timer = \array_values($flusher->timers)[0];
        ($timer['callback'])();

        self::assertFalse($recorder->has_pending());
        self::assertSame(1, StatsQuery::lifetime('quota.denied', ['scope' => 'ai:job-1', 'reason' => 'insufficient']));

        $rows = (array)StatsConnection::db()->exec(
            'SELECT scope, tier FROM `' . StatsConnection::table(StatsConnection::TABLE_QUOTA_SCOPES) . '` WHERE scope = ?',
            ['ai:job-1'],
        );
        self::assertCount(1, $rows);
        self::assertSame('pro', (string)$rows[0]['tier']);
    }

    public function test_worker_stop_removes_timer_and_flushes_pending_stats(): void
    {
        $flusher = new TestTelemetryFlusher();
        $server = $this->server($flusher);
        $server->boot_worker();
        $timer_id = \array_key_first($flusher->timers);

        StatsRecorder::instance()->record('ws.stop.metric', 2);
        $server->stop_worker();

        self::assertSame(1, $flusher->stop_calls);
        self::assertFalse(StatsRecorder::instance()->has_pending());
        self::assertSame([$timer_id], $flusher->removed_timers);
        self::assertSame(2, StatsQuery::lifetime('ws.stop.metric'));
    }

    public function test_telemetry_flush_timer_without_open_db_spools_and_never_throws(): void
    {
        $flusher = new TestTelemetryFlusher();
        $server = $this->server($flusher);
        $server->boot_worker();

        $recorder = StatsRecorder::instance();
        $recorder->record('ws.spool.metric', 4);
        ConnectionManager::instance()->close_sql();

        $timer = \array_values($flusher->timers)[0];
        ($timer['callback'])();

        self::assertFalse($recorder->has_pending());
        self::assertFalse(ConnectionManager::instance()->has_db());
        self::assertNotEmpty(\glob($this->spool_dir . 'telemetry-stats*.spool') ?: []);
    }

    public function test_run_wires_worker_start_and_stop_to_injected_flusher(): void
    {
        $source = (string)\file_get_contents(\dirname(__DIR__, 3) . '/engine/Atomic/Plugins/WebSockets/Server.php');

        self::assertStringContainsString('$self->handle_worker_start();', $source);
        self::assertStringContainsString('$worker->onWorkerStop = function() use ($self): void {', $source);
        self::assertStringContainsString('$self->handle_worker_stop();', $source);
        self::assertStringContainsString('$this->telemetry_flusher->start();', $source);
        self::assertStringContainsString('$this->telemetry_flusher->stop();', $source);
        self::assertStringNotContainsString('Workerman\\Timer', $source);
    }

    private function server(TestTelemetryFlusher $flusher): TelemetryFlushingWebSocketServer
    {
        return new TelemetryFlushingWebSocketServer(
            'tcp://127.0.0.1:0',
            1,
            Server::MODE_FOREGROUND,
            $flusher
        );
    }
}
