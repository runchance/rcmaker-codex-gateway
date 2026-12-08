<?php
declare(strict_types=1);
namespace app\gateway\model;

use app\gateway\database\Schema;
use support\browser\LinuxBrowserSandbox;

/** Persistent private-browser control state and bounded command queue shared by API and browser worker. */
final class BrowserState
{
    /** Shared cadence/expiry: allow two idle samples plus CDP latency, without increasing idle CPU. */
    public const IDLE_CAPABILITY_REFRESH_SECONDS = 8.0;
    public const CAPABILITY_MAX_AGE_SECONDS = 20;
    /** SQLite reservations can briefly delay heartbeat writes; this is liveness, not a task timeout. */
    public const WORKER_HEARTBEAT_MAX_AGE_SECONDS = 30;

    /**
     * Check worker liveness consistently without treating a live worker as a ready browser.
     * @param array $state Durable browser state; a missing/zero heartbeat means not initialized.
     * @param int|null $now Unix seconds, or the current clock; an explicit clock supports isolated checks.
     * @return bool Whether the last worker heartbeat is within the bounded liveness window.
     */
    public static function isWorkerReady(array $state, ?int $now = null): bool
    {
        $heartbeat = (int) ($state['worker_heartbeat'] ?? 0);
        return $heartbeat > 0 && $heartbeat >= ($now ?? time()) - self::WORKER_HEARTBEAT_MAX_AGE_SECONDS;
    }

    /** Read the singleton state and exhaust the result before returning to the browser loop. @return array @throws GatewayError */
    public static function state(): array
    {
        $rows = SDB(null, 'medoo', 'sqlite')->table('gateway_browser_state')->where('id', 1)->limit(1)->select();
        $row = $rows[0] ?? null;
        if (!is_array($row)) {
            throw new GatewayError('BROWSER_STATE_UNAVAILABLE', '浏览器工作区状态暂不可读取。', 503);
        }
        return $row;
    }

    /** Safe API snapshot; process paths and launch nonce stay local. @return array */
    public static function snapshot(): array
    {
        $row = self::state();
        return [
            'status' => $row['status'],
            'browser_kind' => $row['browser_kind'],
            'browser_pid' => $row['browser_pid'] === null ? null : (int) $row['browser_pid'],
            'network_revision' => $row['network_revision'] === null ? null : (int) $row['network_revision'],
            'active_target' => $row['active_target'],
            'surface_generation' => (int) $row['surface_generation'],
            'document_nonce' => $row['document_nonce'],
            'lease_mode' => $row['lease_mode'],
            'url' => $row['url'],
            'title' => $row['title'],
            'tabs' => json_decode((string) $row['tabs_json'], true, 32, JSON_THROW_ON_ERROR),
            'viewport' => ['width' => (int) $row['viewport_width'], 'height' => (int) $row['viewport_height']],
            'screenshot_sequence' => (int) $row['screenshot_sequence'],
            'screenshot_mime' => $row['screenshot_mime'],
            'worker_ready' => self::isWorkerReady($row),
            'auto_start' => (int) ($row['auto_start'] ?? 0) === 1,
            'profile_reset_required' => (int) ($row['profile_reset_required'] ?? 0) === 1,
            'setup_completed' => (int) ($row['setup_completed'] ?? 0) === 1,
            'last_error' => $row['last_error'],
            'updated_at' => (int) $row['updated_at'],
        ];
    }

    /** Publish selected fields on the singleton within the caller's short transaction. @throws GatewayError */
    public static function write(array $values): void
    {
        $values['updated_at'] = time();
        $result = SDB(null, 'medoo', 'sqlite')->table('gateway_browser_state')->where('id', 1)->update($values);
        if (!$result || $result->rowCount() !== 1) {
            throw new GatewayError('BROWSER_STATE_UNAVAILABLE', '浏览器工作区状态写入失败。', 503);
        }
    }

    /** Update worker liveness without changing browser ownership. */
    public static function heartbeat(): void
    {
        self::write(['worker_heartbeat' => time()]);
    }

    /**
     * Reuse the setup browser or reserve its login operation and auto-start state together.
     * @param int $revision Validated network revision for a new launch.
     * @param bool $reuseReady Whether to keep an already ready setup page.
     * @param callable():string $loginUrl Validated destination for the manual setup tab.
     * @return array{id?:int|null,status:string} Durable command or observed browser state.
     * @throws GatewayError STORAGE_BUSY if the request has not reserved a command or changed auto-start.
     */
    public static function requestLogin(int $revision, bool $reuseReady, callable $loginUrl): array
    {
        if ($reuseReady && self::state()['status'] === 'ready' && !self::profileResetPending()) {
            return ['status' => 'ready'];
        }
        return Schema::transaction(static function () use ($revision, $reuseReady, $loginUrl): array {
            if (self::profileResetPending()) {
                throw new GatewayError('BROWSER_PROFILE_RESET_PENDING', '浏览器资料正在清空，请等待操作结束。', 409);
            }
            $state = self::state();
            if ($state['status'] === 'ready') {
                if ($reuseReady) return ['status' => 'ready'];
                // Explicit login may navigate only the manual setup tab.
                $result = ['id' => self::enqueueUnlocked('navigate', ['url' => $loginUrl()], true), 'status' => 'queued'];
            } elseif ($state['status'] === 'starting') {
                $pending = SDB(null, 'medoo', 'sqlite')->table('gateway_browser_commands')->where('action', 'start')
                    ->where('status', 'IN', ['queued', 'running'])->order([['id', 'ASC']])->find('id');
                if ($pending === false) {
                    throw new GatewayError('BROWSER_STATE_UNAVAILABLE', '浏览器启动状态暂不可读取。', 503);
                }
                $result = ['id' => is_array($pending) ? (int) $pending['id'] : null, 'status' => 'starting'];
            } elseif ($state['status'] === 'stopped') {
                $id = self::enqueueUnlocked('start', ['revision' => $revision, 'browser' => 'bundled'], false);
                $result = ['id' => $id, 'status' => 'queued'];
            } else {
                throw new GatewayError('BROWSER_RESTART_REQUIRED', '浏览器状态需要恢复，请重试登录检查。', 409);
            }
            if ((int) $state['auto_start'] !== 1) self::write(['auto_start' => 1]);
            return $result;
        }, waitForWriter: false);
    }

    /** Enqueue an immutable command; concurrent connector checks reuse the same runtime's active check.
     * @return int New or matching active command ID. @throws GatewayError On unavailable browser state.
     */
    public static function enqueue(string $action, array $payload, bool $documentBound = true, string $requiredLease = 'manual'): int
    {
        return Schema::transaction(fn(): int => self::enqueueUnlocked($action, $payload, $documentBound, $requiredLease));
    }

    /**
     * Admit one background draft on the existing browser queue without reserving a task surface.
     * @param array $payload Bounded request excerpt, selected model/effort and stable request key.
     * @return int|null Command ID for a draft or its replay, or null while another draft is active.
     * @throws GatewayError If browser state cannot be read or the queue is unavailable.
     */
    public static function enqueueComposerSuggestion(array $payload): ?int
    {
        return Schema::transaction(function () use ($payload): ?int {
            $state = self::state();
            if ($state['status'] !== 'ready' || !self::isWorkerReady($state) || empty($state['launch_nonce'])) return null;
            $payload['launch_nonce'] = $state['launch_nonce'];
            $query = SDB(null, 'medoo', 'sqlite')->table('gateway_browser_commands')->where('action', 'composer_suggestion');
            $latest = $query->order([['id','DESC']])->limit(1)->find('id,status,created_at,payload_json');
            if ($latest === false) throw new GatewayError('BROWSER_STATE_UNAVAILABLE', '建议请求状态暂不可读取。', 503);
            if (is_array($latest)) {
                $previous = json_decode((string) $latest['payload_json'], true);
                $active = in_array($latest['status'], ['queued','running'], true);
                $sameLaunch = ($previous['launch_nonce'] ?? null) === $payload['launch_nonce'];
                if ($active && (!$sameLaunch || (int) ($previous['deadline_at'] ?? 0) <= time())) {
                    self::finishComposerSuggestion((int) $latest['id'], is_array($previous) ? $previous : []);
                    $active = false;
                }
                if ($latest['created_at'] >= time() - 180 && ($previous['request_key'] ?? null) === $payload['request_key']
                    && $sameLaunch && ($previous['effort'] ?? null) === $payload['effort']) return (int) $latest['id'];
                if ($active) return null;
            }
            return self::enqueueUnlocked('composer_suggestion', $payload, false);
        });
    }

    /** Return one draft command's transport state, scoped to its immutable queue identity. */
    public static function composerSuggestionStatus(int $commandId): ?array
    {
        $row = SDB(null, 'medoo', 'sqlite')->table('gateway_browser_commands')->where('id', $commandId)
            ->where('action','composer_suggestion')->find('status,result_json');
        if ($row === false) throw new GatewayError('BROWSER_STATE_UNAVAILABLE', '建议请求状态暂不可读取。', 503);
        return $row;
    }

    /**
     * Inspect optional suggestion work without including prompts or drafts in the task list.
     * @param int $page One-based console page. @param int $pageSize Validated page size.
     * @return array Bounded queue metadata and pagination.
     * @throws GatewayError If the suggestion log is unavailable.
     */
    public static function composerSuggestionHistory(int $page, int $pageSize): array
    {
        $db = SDB(null, 'medoo', 'sqlite');
        $query = static fn() => $db->table('gateway_browser_commands')->where('action','composer_suggestion');
        $total = $query()->count();
        if (!is_numeric($total)) throw new GatewayError('BROWSER_STATE_UNAVAILABLE', '建议请求状态暂不可读取。', 503);
        $pages = max(1, (int) ceil($total / $pageSize));
        if ($page > $pages) return ['items'=>[], 'total'=>(int) $total, 'pages'=>$pages];
        $rows = $query()->order([['id','DESC']])->limit($pageSize, ($page - 1) * $pageSize)
            ->select('id,status,created_at,started_at,finished_at,payload_json');
        if (!is_array($rows)) throw new GatewayError('BROWSER_STATE_UNAVAILABLE', '建议请求状态暂不可读取。', 503);
        $items = [];
        foreach ($rows as $row) {
            $payload = json_decode((string) $row['payload_json'], true);
            unset($row['payload_json']);
            $items[] = $row + ['model'=>(string) ($payload['physical_model'] ?? $payload['model'] ?? ''),
                'effort'=>(string) ($payload['effort'] ?? '')];
        }
        return ['items'=>$items,'total'=>(int) $total,'pages'=>$pages];
    }

    /**
     * Settle a draft and discard its transient source excerpt.
     * @param int $commandId One immutable suggestion command.
     * @param array $payload Original command metadata, including its replay key.
     * @param string $text Final Web draft, or empty for a skipped or unverified suggestion.
     * @throws GatewayError If the terminal state cannot be saved.
     */
    public static function finishComposerSuggestion(int $commandId, array $payload, string $text = ''): void
    {
        unset($payload['prompt']);
        $updated = SDB(null, 'medoo', 'sqlite')->table('gateway_browser_commands')->where('id', $commandId)
            ->where('action','composer_suggestion')->where('status','IN',['queued','running'])->update([
                'status'=>$text === '' ? 'failed' : 'succeeded',
                'payload_json'=>json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                'result_json'=>json_encode(['text'=>$text], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                'finished_at'=>time(),
            ]);
        if (!$updated) throw new GatewayError('BROWSER_STATE_UNAVAILABLE', '建议请求结果无法保存。', 503);
    }

    /** Reserve an automatic model probe in the caller's catalog transaction. */
    public static function enqueueModelProbeUnlocked(bool $background): int
    {
        return self::enqueueUnlocked('probe_models', $background ? ['background'=>true] : [], !$background);
    }

    /** Enqueue within the caller's existing writer transaction; never call outside Schema::transaction.
     * @param string $action Existing worker command. @param array $payload Immutable command data.
     * @param bool $documentBound Bind to the manual document. @param string $requiredLease Required owner.
     * @return int Durable command ID. @throws GatewayError On unavailable, busy or stale browser state.
     */
    private static function enqueueUnlocked(string $action, array $payload, bool $documentBound, string $requiredLease = 'manual'): int
    {
        $state = self::state();
        $db = SDB(null, 'medoo', 'sqlite');
        self::assertNotRestarting();
        if (!self::isWorkerReady($state)) {
            throw new GatewayError('BROWSER_WORKER_UNAVAILABLE', '浏览器控制进程尚未就绪。', 503);
        }
        $reset = $db->table('gateway_browser_commands')->where('action', 'reset_profile')
            ->where('status', 'IN', ['queued', 'running'])->find();
        if ($reset === false) throw new GatewayError('BROWSER_STATE_UNAVAILABLE', '浏览器操作状态暂不可读取。', 503);
        if (is_array($reset) || ($action !== 'reset_profile' && (int) ($state['profile_reset_required'] ?? 0) === 1)) {
            throw new GatewayError('BROWSER_PROFILE_RESET_PENDING', '浏览器资料正在清空，请等待操作结束。', 409);
        }
        if ($action === 'reset_profile') {
            if (isset($payload['login_reminder_id'])) BrowserLoginLifecycle::assertReminderUnlocked((string) $payload['login_reminder_id']);
            self::assertProfileResetIdle();
        }
        if ($action === 'restart') self::assertRestartIdle();
        if ($action === 'setup_linux_sandbox'
            && ($state['status'] !== 'stopped' || $state['last_error'] !== LinuxBrowserSandbox::UNAVAILABLE)) {
            throw new GatewayError('BROWSER_SANDBOX_SETUP_NOT_NEEDED', '当前浏览器无需安装 Linux 沙箱组件。', 409);
        }
        if (in_array($action, ['start', 'install', 'setup_linux_sandbox'], true)) {
            // Concurrent console requests share one launch or one component preparation.
            $pending = $db->table('gateway_browser_commands')->where('action', $action)
                ->where('status', 'IN', ['queued', 'running'])->order([['id', 'ASC']])->find('id,payload_json');
            if ($pending === false) throw new GatewayError('BROWSER_STATE_UNAVAILABLE', '浏览器启动状态暂不可读取。', 503);
            if (is_array($pending)) {
                if ($action === 'install' && (int) (json_decode((string) $pending['payload_json'], true)['revision'] ?? 0)
                    !== (int) ($payload['revision'] ?? 0)) {
                    throw new GatewayError('BROWSER_INSTALL_NETWORK_CHANGED', '请等待正在进行的浏览器组件准备完成，再使用新的网络设置。', 409);
                }
                return (int) $pending['id'];
            }
        }
        if (!in_array($action, ['start', 'restart', 'install', 'reset_profile', 'setup_linux_sandbox'], true) && $state['status'] === 'stopped') {
            throw new GatewayError('BROWSER_NOT_RUNNING', '请先启动受控浏览器。', 409);
        }
        if ($documentBound && $state['lease_mode'] !== $requiredLease) {
            if ($requiredLease === 'automation') {
                throw new GatewayError('BROWSER_MANUAL_OWNS_SURFACE', '页面当前由人工控制，自动任务未取得控制权。', 409);
            }
            throw new GatewayError('BROWSER_AUTOMATION_OWNS_SURFACE', '自动任务正在控制页面，请先切换为人工接管。', 409);
        }
        if ($action === 'verify_connector') {
            // Admission and lookup share the writer lock, including automatic/manual races.
            // Never adopt a different connector, an old runtime, or an expired queued check.
            $generation = ConnectorState::runtimeGeneration();
            $payload['runtime_generation'] ??= $generation;
            $checks = $db->table('gateway_browser_commands')->where('action', 'verify_connector')
                ->where('status', 'IN', ['queued', 'running'])->order([['id', 'ASC']])->limit(32)->select();
            if ($checks === false) throw new GatewayError('BROWSER_STATE_UNAVAILABLE', '浏览器操作状态暂不可读取。', 503);
            foreach ($checks as $check) {
                $pendingPayload = json_decode((string) $check['payload_json'], true);
                if (!is_array($pendingPayload)
                    || ($check['status'] === 'queued' && (int) $check['created_at'] < time() - 180)) continue;
                if (hash_equals($generation, (string) $payload['runtime_generation'])
                    && isset($pendingPayload['runtime_generation'])
                    && hash_equals($generation, (string) $pendingPayload['runtime_generation'])
                    && hash_equals((string) ($payload['connector_name'] ?? ''), (string) ($pendingPayload['connector_name'] ?? ''))) {
                    return (int) $check['id'];
                }
            }
        }
        $pending = $db->table('gateway_browser_commands')->where('status', 'queued')->count();
        if ($pending === false || $pending === null || $pending > 24) {
            throw new GatewayError('BROWSER_COMMAND_BUSY', '浏览器操作队列繁忙，请稍后重试。', 409);
        }
        $row = [
            'action' => $action,
            'surface_generation' => (int) $state['surface_generation'],
            'document_nonce' => $documentBound ? $state['document_nonce'] : null,
            'payload_json' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'status' => 'queued',
            'created_at' => time(),
        ];
        if (!$db->table('gateway_browser_commands')->add($row)) {
            throw new GatewayError('BROWSER_STATE_UNAVAILABLE', '浏览器操作无法入队。', 503);
        }
        if ($action === 'reset_profile') self::write(['profile_reset_required' => 1, 'auto_start' => 0]);
        return (int) $db->id();
    }

    /** Reserve a restart atomically with network application; caller owns the writer transaction.
     * @param int $revision Immutable settings version. @return int|null Command to observe, or no live browser.
     * @throws GatewayError If work is in progress; no running task is interrupted.
     */
    public static function restartForNetworkUnlocked(int $revision): ?int
    {
        $pending = SDB(null, 'medoo', 'sqlite')->table('gateway_browser_commands')->where('action', 'restart')
            ->where('status', 'IN', ['queued', 'running'])->find();
        if ($pending === false) throw new GatewayError('BROWSER_STATE_UNAVAILABLE', '浏览器操作状态暂不可读取。', 503);
        if (is_array($pending)) {
            $payload = json_decode((string) $pending['payload_json'], true, 32, JSON_THROW_ON_ERROR);
            if ((int) ($payload['revision'] ?? 0) === $revision) return (int) $pending['id'];
            self::assertNotRestarting();
        }
        $state = self::state();
        if ($state['status'] === 'stopped' && empty($state['browser_pid'])) return null;
        if ($state['status'] === 'ready' && (int) $state['network_revision'] === $revision) return null;
        if ($state['status'] === 'starting') {
            throw new GatewayError('BROWSER_RESTART_BUSY', '浏览器正在启动，请等待完成后再应用网络设置。', 409);
        }
        return self::enqueueUnlocked('restart', ['revision' => $revision, 'browser' => 'bundled'], false);
    }

    /** Fence new browser work during a queued/running restart; admission callers hold the same writer lock.
     * @return void @throws GatewayError Until the durable restart succeeds or fails.
     */
    public static function assertNotRestarting(): void
    {
        $row = SDB(null, 'medoo', 'sqlite')->table('gateway_browser_commands')->where('action', 'restart')
            ->where('status', 'IN', ['queued', 'running'])->find('id');
        if ($row === false) throw new GatewayError('BROWSER_STATE_UNAVAILABLE', '浏览器操作状态暂不可读取。', 503);
        if (is_array($row)) throw new GatewayError('BROWSER_RESTART_PENDING', '浏览器正在应用网络和时区设置，请等待重新初始化完成。', 409);
    }

    /** Require idle durable work at reservation and again before stopping Chrome.
     * @param int|null $commandId Own restart command, excluded from the idle check.
     * @return void @throws GatewayError While any Web turn or other command can still use Chrome.
     */
    public static function assertRestartIdle(?int $commandId = null): void
    {
        try {
            self::assertProfileResetIdle($commandId);
            $db = SDB(null, 'medoo', 'sqlite');
            $activities = $db->table('gateway_mcp_activities')->where('status', 'active')->count();
            $calls = $db->table('gateway_tool_invocations')->where('status', 'IN', ['registered', 'delivered'])->count();
            if (!is_numeric($activities) || !is_numeric($calls)) {
                throw new GatewayError('BROWSER_STATE_UNAVAILABLE', '浏览器任务状态暂不可读取。', 503);
            }
            if ((int) $activities > 0 || (int) $calls > 0) {
                throw new GatewayError('BROWSER_PROFILE_BUSY', 'Active tool work still owns the browser.', 409);
            }
        } catch (GatewayError $error) {
            if ($error->errorCode !== 'BROWSER_PROFILE_BUSY') throw $error;
            throw new GatewayError('BROWSER_RESTART_BUSY', '仍有浏览器操作或网页任务在运行，设置已保存，请等待完成后再应用。', 409);
        }
    }

    /** Reject profile clearing while a browser command or Web turn can still use the private Chrome. */
    public static function assertProfileResetIdle(?int $resetCommandId = null): void
    {
        $db = SDB(null, 'medoo', 'sqlite');
        $responses = $db->table('gateway_response_jobs')->where('status', 'IN', ['queued', 'running'])->count();
        $turns = $db->table('gateway_task_turns')
            ->where('status', 'IN', ['queued', 'submit_intent', 'submitted', 'running'])->count();
        $commands = $db->table('gateway_browser_commands')->where('status', 'IN', ['queued', 'running'])
            ->where('action', '<>', 'composer_suggestion');
        if ($resetCommandId !== null) $commands->where('id', '<>', $resetCommandId);
        $otherCommands = $commands->count();
        if ($responses === false || $turns === false || $otherCommands === false) {
            throw new GatewayError('BROWSER_STATE_UNAVAILABLE', '浏览器任务状态暂不可读取。', 503);
        }
        if ((int) $responses > 0 || (int) $turns > 0 || (int) $otherCommands > 0) {
            throw new GatewayError('BROWSER_PROFILE_BUSY', '仍有浏览器操作或网页任务在运行，请等待完成后再清空登录资料。', 409);
        }
    }

    /** Whether a profile reset remains required, including after a failed or interrupted command. */
    public static function profileResetPending(): bool
    {
        if ((int) (self::state()['profile_reset_required'] ?? 0) === 1) return true;
        $row = SDB(null, 'medoo', 'sqlite')->table('gateway_browser_commands')->where('action', 'reset_profile')
            ->where('status', 'IN', ['queued', 'running'])->find();
        if ($row === false) throw new GatewayError('BROWSER_STATE_UNAVAILABLE', '浏览器操作状态暂不可读取。', 503);
        return is_array($row);
    }

    /**
     * Claim a command, fencing manual UI actions to their original surface.
     * Task-owned turns use TaskLedger's own surface/epoch fences in the browser worker, so an
     * unrelated console-tab or browser-generation change must not strand an unsent response.
     * Empty ticks use a read-only preflight; any candidate is reselected and fenced inside the
     * original writer transaction. An enqueue racing an empty sample is picked up next tick.
     * A busy writer leaves all commands queued so the browser can continue observing pages.
     * @param list<int> $deferredIds Commands temporarily awaiting a prerequisite on this worker.
     * @return array|null Claimed command, or null when no command is ready.
     * @throws GatewayError When durable queue state cannot be read or updated.
     */
    public static function claim(array $deferredIds = []): ?array
    {
        $queued = static function () use ($deferredIds) {
            $query = SDB(null, 'medoo', 'sqlite')->table('gateway_browser_commands')->where('status', 'queued');
            return $deferredIds === [] ? $query : $query->where('id', 'NOT IN', $deferredIds);
        };
        $candidate = $queued()->limit(1)->find('id');
        if ($candidate === false) {
            throw new GatewayError('BROWSER_STATE_UNAVAILABLE', '浏览器操作队列暂不可读取。', 503);
        }
        if ($candidate === null) return null;
        $rejected = null;
        $claim = function () use (&$rejected, $queued): ?array {
            $db = SDB(null, 'medoo', 'sqlite');
            $state = self::state();
            if ((int) ($state['profile_reset_required'] ?? 0) === 1) {
                $row = $queued()->where('action', 'reset_profile')->order([['id', 'ASC']])->find();
                if ($row === false) throw new GatewayError('BROWSER_STATE_UNAVAILABLE', '浏览器操作队列暂不可读取。', 503);
                if (!is_array($row)) return null;
            } else {
                // A fresh tool task may already be queued while the tunnel reconnects. Its deferred
                // command must not starve the one no-side-effect check needed before it can send.
                $row = $state['status'] === 'ready' && ConnectorState::runtimeCheckPending()
                    ? $queued()->where('action', 'verify_connector')->order([['id', 'ASC']])->find()
                    : null;
                if ($row === null) {
                    $query = $queued();
                    // Deferred model work must not repeatedly reclaim the head of the queue ahead
                    // of the start/install command that makes its own execution possible.
                    if ($state['status'] !== 'ready') {
                        // A queued login/native operation cannot overtake slow Chrome startup.
                        $query->where('action', 'IN', ['install', 'setup_linux_sandbox', 'start', 'restart', 'stop', 'reset_profile']);
                    } else $query->where('action', '<>', 'composer_suggestion');
                    $row = $query->order([['id', 'ASC']])->find();
                    if ($row === null && $state['status'] === 'ready') {
                        $row = $queued()->where('action','composer_suggestion')->order([['id','ASC']])->find();
                    }
                }
            }
            if ($row === false) {
                throw new GatewayError('BROWSER_STATE_UNAVAILABLE', '浏览器操作队列暂不可读取。', 503);
            }
            if (!is_array($row)) {
                return null;
            }
            $maxQueueAge = in_array($row['action'], ['reset_profile', 'restart'], true) ? 600
                : (in_array((string) $row['action'], ['chatgpt_text', 'verify_connector', 'probe_models'], true) ? 180 : 30);
            if ((int) $row['created_at'] < time() - $maxQueueAge
                && !self::ownedTaskQueueDeadlineOpen($row)) {
                if ($row['action'] === 'composer_suggestion') {
                    self::finishComposerSuggestion((int)$row['id'], json_decode($row['payload_json'], true, 32, JSON_THROW_ON_ERROR));
                    return null;
                }
                $rejected = ['command'=>$row, 'code'=>'BROWSER_COMMAND_EXPIRED', 'message'=>'浏览器操作等待过久，已取消。'];
                self::finish((int)$row['id'], false, ['code'=>$rejected['code'], 'message'=>$rejected['message']]);
                return null;
            }
            // Connector verification navigates to its own check page. A harmless page change
            // after enqueue must not discard the automatic runtime recheck before it starts.
            $documentBound = !in_array($row['action'], ['install', 'setup_linux_sandbox', 'start', 'restart', 'stop', 'reset_profile', 'lease', 'new_tab', 'switch_tab', 'close_tab', 'chatgpt_text', 'verify_connector', 'native_window', 'composer_suggestion'], true);
            if ($row['action'] === 'probe_models') $documentBound = false;
            $pageIndependent = in_array($row['action'], ['chatgpt_text', 'verify_connector', 'reset_profile', 'restart', 'composer_suggestion'], true);
            if ((!$pageIndependent && (int) $row['surface_generation'] !== (int) $state['surface_generation'])
                || ($documentBound && $row['document_nonce'] !== $state['document_nonce'])) {
                $rejected = ['command'=>$row, 'code'=>'BROWSER_SURFACE_STALE', 'message'=>'页面已变化，旧操作未执行。'];
                self::finish((int)$row['id'], false, ['code'=>$rejected['code'], 'message'=>$rejected['message']]);
                return null;
            }
            $claimed = $db->table('gateway_browser_commands')->where('id', $row['id'])->where('status', 'queued')->update([
                'status' => 'running', 'started_at' => time(),
            ]);
            if (!$claimed || $claimed->rowCount() !== 1) {
                return null;
            }
            $row['payload'] = json_decode($row['payload_json'], true, 32, JSON_THROW_ON_ERROR);
            return $row;
        };
        try {
            $claimedCommand = Schema::transaction($claim, waitForWriter: false);
        } catch (GatewayError $error) {
            if ($error->errorCode === 'STORAGE_BUSY') return null;
            throw $error;
        }
        // ResponseJob owns its own transactions; do not nest BEGIN IMMEDIATE. If this process
        // exits here, recoverInterrupted rechecks the still-bound unsent task on the next boot.
        if (is_array($rejected)) self::rejectQueuedResponse($rejected['command'], $rejected['code'], $rejected['message']);
        return $claimedCommand;
    }

    /**
     * A durable task can wait for shared browser readiness longer than a UI command.
     * Use its already-pinned deadline without extending it or loading archived context.
     * Stale, terminal and unowned commands retain the ordinary queue-age protection.
     */
    private static function ownedTaskQueueDeadlineOpen(array $command): bool
    {
        if ($command['action'] !== 'chatgpt_text') return false;
        $payload = json_decode((string)$command['payload_json'], true);
        if (!is_string($payload['response_id'] ?? null)) return false;
        $db = SDB(null, 'medoo', 'sqlite');
        $job = $db->table('gateway_response_jobs')->where('id', $payload['response_id'])
            ->find('id,command_id,durable_turn_id,generation_id,status');
        if ($job === false) throw new GatewayError('BROWSER_STATE_UNAVAILABLE', 'Task command ownership is unavailable.', 503);
        if (!is_array($job) || (int)$job['command_id'] !== (int)$command['id']
            || !in_array($job['status'], ['queued','running'], true)) return false;
        $turn = $db->table('gateway_task_turns')->where('id', $job['durable_turn_id'])
            ->find('response_id,generation_id,status,deadline_at');
        if ($turn === false) throw new GatewayError('BROWSER_STATE_UNAVAILABLE', 'Task command deadline is unavailable.', 503);
        return is_array($turn) && $turn['response_id'] === $job['id'] && $turn['generation_id'] === $job['generation_id']
            && in_array($turn['status'], ['queued','submit_intent','submitted','running'], true)
            && (int)$turn['deadline_at'] > time();
    }

    /** Publish the rejected command's still-bound response terminal after the queue transaction. */
    private static function rejectQueuedResponse(array $command, string $code, string $message): void
    {
        $id = (int) $command['id'];
        if (($command['action'] ?? '') !== 'chatgpt_text') return;
        $job = SDB(null, 'medoo', 'sqlite')->table('gateway_response_jobs')->where('command_id', $id)
            ->where('status', 'IN', ['queued', 'running'])->find('id,status');
        if ($job === false) throw new GatewayError('storage_unavailable', '被拒绝的浏览器命令无法同步任务状态。', 503);
        if (is_array($job)) ResponseJob::fail((string) $job['id'], $code, $message, $job['status'] === 'running');
    }

    /** Set one terminal command result. Caller may invoke inside an existing transaction. */
    public static function finish(int $id, bool $ok, array $result): void
    {
        $status = $ok ? 'succeeded' : 'failed';
        $updated = SDB(null, 'medoo', 'sqlite')->table('gateway_browser_commands')->where('id', $id)->where('status', 'IN', ['queued', 'running'])->update([
            'status' => $status,
            'result_json' => json_encode($result, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'finished_at' => time(),
        ]);
        if (!$updated) {
            throw new GatewayError('BROWSER_STATE_UNAVAILABLE', '浏览器操作结果无法保存。', 503);
        }
    }

    /**
     * Record bounded startup diagnostics without changing the command lifecycle or admitting
     * downstream work. Terminal/recovered commands cannot be overwritten by late stage callbacks.
     * @param int $id Running start or restart command ID.
     * @param array $progress Non-secret stage/elapsed/PID metadata from its owning browser worker.
     * @throws GatewayError When the diagnostic update cannot be persisted.
     */
    public static function startupProgress(int $id, array $progress): void
    {
        self::recordCommandProgress($id, ['start', 'restart'], $progress);
    }

    /** @param int $id Owning install command. @param array $progress Stage and optional download percentage. */
    public static function installProgress(int $id, array $progress): void
    {
        self::recordCommandProgress($id, ['install'], ['progress' => $progress]);
    }

    /** Update only the matching running command, leaving any terminal result intact. */
    private static function recordCommandProgress(int $id, array $actions, array $progress): void
    {
        $updated = SDB(null, 'medoo', 'sqlite')->table('gateway_browser_commands')->where('id', $id)
            ->where('action', 'IN', $actions)->where('status', 'running')->update([
                'result_json'=>json_encode($progress, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            ]);
        if ($updated === false) throw new GatewayError('BROWSER_STATE_UNAVAILABLE', '浏览器操作进度暂不可保存。', 503);
    }

    /** @return array|null Active browser installation for a console that reopened during preparation. */
    public static function installPreparation(): ?array
    {
        $row = SDB(null, 'medoo', 'sqlite')->table('gateway_browser_commands')->where('action', 'install')
            ->where('status', 'IN', ['queued', 'running'])->order([['id', 'ASC']])->find('id,status,result_json');
        if ($row === false) throw new GatewayError('BROWSER_STATE_UNAVAILABLE', '浏览器操作状态暂不可读取。', 503);
        if (!is_array($row)) return null;
        $result = json_decode((string) $row['result_json'], true);
        return ['id' => (int) $row['id'], 'status' => $row['status'], 'progress' => $result['progress'] ?? null];
    }

    /**
     * Close a browser command whose only remaining host result is explicitly unknown.
     * The Codex result, task attention state, and original tool-call response are retained;
     * this only releases an orphaned page polling command after the capability is revoked.
     */
    public static function finishUnknownToolCommand(int $id, string $responseId): bool
    {
        return Schema::transaction(static fn(): bool => self::finishUnknownToolCommandUnlocked($id, $responseId));
    }

    /** Apply the same fenced terminal transition during a live poll or worker recovery. */
    private static function finishUnknownToolCommandUnlocked(int $id, string $responseId): bool
    {
        $db = SDB(null, 'medoo', 'sqlite');
        $command = $db->table('gateway_browser_commands')->where('id', $id)->where('status', 'running')->find();
        if (!is_array($command) || (string) $command['action'] !== 'chatgpt_text') return false;
        $payload = json_decode((string) $command['payload_json'], true);
        if (!is_array($payload) || (string) ($payload['response_id'] ?? '') !== $responseId) return false;
        $response = $db->table('gateway_response_jobs')->where('id', $responseId)->where('command_id', $id)
            ->find('status,round_kind,durable_turn_id');
        if (!is_array($response) || (string) $response['status'] !== 'completed'
            || (string) $response['round_kind'] !== 'tool_call') return false;
        $turnId = (string) ($response['durable_turn_id'] ?? '');
        $turn = $db->table('gateway_task_turns')->where('id', $turnId)->find();
        if (!is_array($turn) || (string) $turn['status'] !== 'needs_attention'
            || (string) $turn['error_code'] !== 'TOOL_OUTCOME_UNKNOWN') return false;
        $task = $db->table('gateway_tasks')->where('id', (string) $turn['task_id'])->find();
        $surface = $db->table('gateway_browser_surfaces')->where('id', (string) $turn['surface_id'])->find();
        $binding = $db->table('gateway_mcp_bindings')->where('turn_id', $turnId)->find();
        if (!is_array($task) || (string) $task['status'] !== 'needs_attention'
            || !is_array($surface) || (string) $surface['status'] !== 'needs_attention'
            || !is_array($binding) || (string) $binding['status'] !== 'revoked') return false;
        $activeResponses = $db->table('gateway_response_jobs')->where('durable_turn_id', $turnId)
            ->where('status', 'IN', ['queued', 'running'])->count();
        $activeActivities = $db->table('gateway_mcp_activities')->where('binding_id', (string) $binding['id'])
            ->where('status', 'active')->count();
        $pendingCalls = $db->table('gateway_tool_invocations')->where('binding_id', (string) $binding['id'])
            ->where('status', 'IN', ['registered', 'delivered'])->count();
        $unknownCalls = $db->table('gateway_tool_invocations')->where('binding_id', (string) $binding['id'])
            ->where('status', 'unknown')->count();
        if (!is_numeric($activeResponses) || (int) $activeResponses !== 0
            || !is_numeric($activeActivities) || (int) $activeActivities !== 0
            || !is_numeric($pendingCalls) || (int) $pendingCalls !== 0
            || !is_numeric($unknownCalls) || (int) $unknownCalls === 0) return false;
        self::finish($id, false, [
            'code' => 'TOOL_OUTCOME_UNKNOWN',
            'message' => '本机工具结果需要在任务时间线确认；网页命令已停止等待，未重发或改变结果。',
        ]);
        return true;
    }

    /** Return a claimed command to the queue only when no external effect has started. */
    public static function defer(int $id): void
    {
        $updated = SDB(null, 'medoo', 'sqlite')->table('gateway_browser_commands')
            ->where('id', $id)->where('status', 'running')->update([
                'status' => 'queued', 'started_at' => null,
            ]);
        if (!$updated || $updated->rowCount() !== 1) {
            throw new GatewayError('BROWSER_STATE_UNAVAILABLE', '浏览器操作无法安全延后。', 503);
        }
    }

    /** Fail commands left in running state by a worker restart; they are never replayed automatically. */
    public static function recover(): void
    {
        Schema::transaction(function (): void {
            $db = SDB(null, 'medoo', 'sqlite');
            $rows = $db->table('gateway_browser_commands')->where('status', 'running')->select();
            if ($rows === false) {
                throw new GatewayError('BROWSER_STATE_UNAVAILABLE', '浏览器操作恢复失败。', 503);
            }
            foreach ($rows as $row) {
                if ($row['action'] === 'composer_suggestion') {
                    self::finishComposerSuggestion((int)$row['id'], json_decode((string)$row['payload_json'], true) ?: []);
                    continue;
                }
                $payload = (string) $row['action'] === 'chatgpt_text'
                    ? json_decode((string) $row['payload_json'], true) : null;
                if (is_array($payload) && is_string($payload['response_id'] ?? null)
                    && self::finishUnknownToolCommandUnlocked((int) $row['id'], $payload['response_id'])) continue;
                $result = ['code'=>'BROWSER_COMMAND_INTERRUPTED', 'message'=>'浏览器控制进程已重启，操作结果未知，请重新执行。'];
                if (in_array($row['action'], ['start', 'restart'], true)) {
                    $progress = json_decode((string) ($row['result_json'] ?? ''), true);
                    if (is_array($progress) && ($progress['status'] ?? '') === 'starting') $result['startup'] = $progress;
                }
                self::finish((int) $row['id'], false, $result);
            }
            self::write(['worker_heartbeat' => time()]);
        });
    }

    /** Atomically transfer the surface lease and invalidate commands from the previous controller. @return int */
    public static function setLease(string $mode): int
    {
        if (!in_array($mode, ['manual', 'automation'], true)) {
            throw new GatewayError('INVALID_BROWSER_LEASE', '浏览器控制模式无效。');
        }
        return Schema::transaction(function () use ($mode): int {
            if (self::profileResetPending()) {
                throw new GatewayError('BROWSER_PROFILE_RESET_PENDING', '浏览器资料正在清空，请等待操作结束。', 409);
            }
            $state = self::state();
            if ($state['lease_mode'] === $mode) {
                return (int) $state['surface_generation'];
            }
            $generation = (int) $state['surface_generation'] + 1;
            self::write(['lease_mode' => $mode, 'surface_generation' => $generation]);
            ModelCatalog::advanceSurfaceGeneration((int) $state['surface_generation'], $generation);
            return $generation;
        });
    }

    /** Persist whether the private browser should start with the application after setup begins. */
    public static function setAutoStart(bool $enabled): void
    {
        Schema::transaction(function () use ($enabled): void {
            if ($enabled && self::profileResetPending()) {
                throw new GatewayError('BROWSER_PROFILE_RESET_PENDING', '浏览器资料正在清空，请等待操作结束。', 409);
            }
            self::write(['auto_start' => $enabled ? 1 : 0]);
        });
    }

    /** Remember that this profile has reached an authenticated ChatGPT editor at least once. */
    public static function markSetupCompleted(): void
    {
        $state = self::state();
        if ((int) ($state['setup_completed'] ?? 0) !== 1) self::write(['setup_completed' => 1]);
    }
}
