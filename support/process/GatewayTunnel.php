<?php
declare(strict_types=1);
namespace support\process;

use app\gateway\database\Schema;
use app\gateway\model\GatewayError;
use app\gateway\model\TunnelRuntime;

/** Isolated owner for tunnel-client installation, health checks and reconnects. */
final class GatewayTunnel
{
    private float $nextAttempt = 0.0;
    private int $settingsVersion = -1;
    private bool $ticking = false;
    private string $incarnation;
    /** @var resource|null */
    private $ownershipLock = null;

    /** Register the existing exclusive owner loop; one tick owns installation/reconnect work at a time. */
    public function __construct($type, $worker, $timer)
    {
        $this->incarnation = bin2hex(random_bytes(16));
        $cleanup = function (): void {
            if ($this->ownershipLock === null) return;
            try { TunnelRuntime::shutdown(); }
            catch (\Throwable $error) { error_log('[gateway-tunnel] shutdown failed: ' . get_class($error)); }
        };
        register_shutdown_function($cleanup);
        if ($type === 'workerman' && is_object($worker)) {
            $previous = $worker->onWorkerStop ?? null;
            $worker->onWorkerStop = static function ($stoppedWorker) use ($cleanup, $previous): void {
                $cleanup();
                if (is_callable($previous)) $previous($stoppedWorker);
            };
        }
        $timer::add(1, function (): void {
            if ($this->ticking) return;
            $this->ticking = true;
            try {
                Schema::initialize();
                $settingsVersion = (int) \app\gateway\model\GatewaySettings::internal()['updated_at'];
                if ($settingsVersion !== $this->settingsVersion) {
                    $this->settingsVersion = $settingsVersion;
                    $this->nextAttempt = 0.0;
                }
                if ($this->ownershipLock === null) {
                    if (microtime(true) < $this->nextAttempt) return;
                    $lock = @fopen(\RC\Config::get('gateway', 'database_file') . '.tunnel.lock', 'c');
                    if ($lock === false) {
                        $this->nextAttempt = microtime(true) + 15;
                        return;
                    }
                    if (!flock($lock, LOCK_EX | LOCK_NB)) {
                        fclose($lock);
                        $this->nextAttempt = microtime(true) + 15;
                        return;
                    }
                    $this->ownershipLock = $lock;
                }
                if (TunnelRuntime::processPreparation($this->incarnation)) $this->nextAttempt = 0.0;
                if (microtime(true) < $this->nextAttempt) return;
                TunnelRuntime::ensureReady();
                $this->nextAttempt = microtime(true) + 5;
            } catch (\Throwable $error) {
                // A worker still waiting for schema initialization or tunnel ownership
                // cannot publish a failure on behalf of the runtime.
                if ($this->ownershipLock !== null) {
                    $code = $error instanceof GatewayError ? $error->errorCode : 'TUNNEL_RUNTIME_ERROR';
                    try { TunnelRuntime::noteFailure($code); } catch (\Throwable) {}
                }
                $this->nextAttempt = microtime(true) + 15;
            } finally {
                $this->ticking = false;
            }
        });
    }
}
