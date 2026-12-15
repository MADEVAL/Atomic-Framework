<?php
declare(strict_types=1);
namespace Engine\Atomic\Plugins\WebSockets;

if (!defined('ATOMIC_START')) exit;

use Engine\Atomic\Core\Log;
use Engine\Atomic\Telemetry\Stats\StatsRecorder;

/**
 * Periodically flushes buffered telemetry statistics from long-lived
 * Workerman WebSocket workers, and flushes once more on worker stop.
 */
class TelemetryFlusher
{
    public const INTERVAL_SECONDS = 60;

    private ?int $timer_id = null;

    public function start(): void
    {
        if ($this->timer_id !== null) {
            return;
        }
        try {
            $timer_id = $this->add_timer(
                self::INTERVAL_SECONDS,
                function (): void {
                    $this->flush();
                }
            );
            if ($timer_id !== false) {
                $this->timer_id = $timer_id;
            }
        } catch (\Throwable $e) {
            Log::debug('[Stats] websocket flush timer registration failed: ' . $e->getMessage());
        }
    }

    public function stop(): void
    {
        $this->stop_timer();
        $this->flush();
    }

    public function flush(): void
    {
        try {
            StatsRecorder::instance()->flush_if_pending();
        } catch (\Throwable $e) {
            Log::debug('[Stats] websocket flush failed: ' . $e->getMessage());
        }
    }

    private function stop_timer(): void
    {
        if ($this->timer_id === null) {
            return;
        }
        $timer_id = $this->timer_id;
        $this->timer_id = null;
        try {
            $this->remove_timer($timer_id);
        } catch (\Throwable $e) {
            Log::debug('[Stats] websocket flush timer removal failed: ' . $e->getMessage());
        }
    }

    protected function add_timer(int $seconds, callable $callback): int|false
    {
        if (!class_exists(\Workerman\Timer::class)) {
            return false;
        }
        $timer_id = \Workerman\Timer::add($seconds, $callback);

        return is_int($timer_id) ? $timer_id : false;
    }

    protected function remove_timer(int $timer_id): void
    {
        if (!class_exists(\Workerman\Timer::class)) {
            return;
        }
        \Workerman\Timer::del($timer_id);
    }
}
