<?php
declare(strict_types=1);
namespace app\gateway\model;

/** Publish only installer stages and byte counts, with bounded writes during transfers. */
final class ComponentPreparationProgress
{
    /**
     * @param callable(array):void $publish Save one observation on the owned preparation record.
     * @return \Closure Receives installer events. Storage errors leave the installer running.
     */
    public static function observer(callable $publish): \Closure
    {
        $previous = null;
        $lastStage = null;
        $lastWrite = 0.0;
        return static function (array $event) use ($publish, &$previous, &$lastStage, &$lastWrite): void {
            $stage = $event['stage'] ?? null;
            if (!in_array($stage, ['detecting', 'locking', 'fetching_manifest', 'downloading',
                'extracting', 'validating', 'installing', 'installed'], true)) return;
            $progress = ['stage' => $stage];
            if ($stage === 'downloading') {
                $downloaded = max(0, (int) ($event['downloaded'] ?? 0));
                $total = max(0, (int) ($event['total'] ?? 0));
                $progress['percent'] = $total > 0 ? (int) floor(100 * min($downloaded, $total) / $total) : null;
            }
            $now = microtime(true);
            if ($lastStage === $stage
                && ($progress === $previous || $now - $lastWrite < 2.0)) return;
            $lastStage = $stage;
            $lastWrite = $now;
            try {
                $publish($progress);
                $previous = $progress;
            } catch (\Throwable) {
                // The terminal installer receipt remains authoritative if progress cannot be saved.
            }
        };
    }
}
