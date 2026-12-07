<?php
declare(strict_types=1);
namespace support\process;

use app\gateway\database\Schema;
use app\gateway\model\TaskMaintenance;
use app\gateway\model\TaskLedger;
use app\gateway\model\CodexIntegration;
use app\gateway\model\GatewayError;
use app\gateway\model\SubagentCapacity;
use RC\Config;

/** Independent storage worker for explicit cleanup batches, empty reservations and nonblocking WAL checkpoints. */
final class GatewayMaintenance
{
    private const WAL_RECLAIM_BYTES = 64 * 1024 * 1024;
    private const WAL_RECLAIM_INTERVAL_SECONDS = 15;
    private const WAL_RECLAIM_TAIL_FRAMES = 64;

    private bool $compressionChecked = false;
    private float $nextWalReclaimAt = 0;
    /** @param string $type Framework runtime. @param mixed $worker Owning worker. @param string $timer Framework timer class. */
    public function __construct($type, $worker, $timer)
    {
        $timer::add(1, function (): void {
            if (!$this->compressionChecked) {
                try {
                    CodexIntegration::upgradeCompressionDefaults();
                    $this->compressionChecked = true;
                } catch (GatewayError $error) {
                    // Retry only transient locks/storage. A conflicting user config stays intact.
                    $this->compressionChecked = !in_array($error->errorCode,['codex_config_busy','storage_busy','storage_unavailable'],true);
                } catch (\Throwable) { /* Startup storage may still be initializing; retry in this isolated worker. */ }
            }
            try {
                $this->maintainWal();
            } catch (\Throwable) {
                // Keep durable WAL records for the next tick or worker restart.
            }
        });
        $timer::add(5, static function (): void {
            try {
                Schema::initialize();
                TaskLedger::retireCancelledUnsentSurfaces();
                if (method_exists(SubagentCapacity::class, 'refreshNativeTerminals')) SubagentCapacity::refreshNativeTerminals();
            } catch (\Throwable) {
                // Ownership and receipt checks are retried here; never fail a parent response.
            }
        });
        $timer::add(300, static function (): void {
            try {
                TaskMaintenance::scheduleInactive();
            } catch (\Throwable) {
                // Retry at the next scan; settings and durable cleanup ownership remain authoritative.
            }
        });
        $timer::add(0.25, static function (): void {
            try {
                Schema::initialize();
                TaskMaintenance::tick(20, 150);
            } catch (\Throwable) {
                // Durable candidates survive retries/restarts; never log task content or credentials.
            }
        });
    }

    private function maintainWal(): void
    {
        $observeWrites = false;
        $now = hrtime(true) / 1e9;
        if ($now >= $this->nextWalReclaimAt) {
            $this->nextWalReclaimAt = $now + self::WAL_RECLAIM_INTERVAL_SECONDS;
            $wal = (string) Config::get('gateway', 'database_file') . '-wal';
            clearstatcache(true, $wal);
            $bytes = @filesize($wal);
            $observeWrites = $bytes !== false && $bytes >= self::WAL_RECLAIM_BYTES;
        }
        // Write-back continues during active work without an admission lock.
        $checkpoint = Schema::checkpointWal($observeWrites);
        if ($checkpoint['busy'] !== 0 || $checkpoint['frames'] < 0) return;
        $fullyCheckpointed = $checkpoint['frames'] === $checkpoint['checkpointed'];
        try {
            if ($checkpoint['data_version'] !== null && ($fullyCheckpointed
                || $checkpoint['frames'] - $checkpoint['checkpointed'] <= self::WAL_RECLAIM_TAIL_FRAMES)) {
                TaskMaintenance::reclaimCheckpointedWal($checkpoint['data_version'], $checkpoint);
            }
        } finally {
            if ($fullyCheckpointed) Schema::reclaimFreePages();
        }
    }
}
