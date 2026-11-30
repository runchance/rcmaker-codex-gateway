<?php
declare(strict_types=1);
namespace app\gateway_entry\http;

use RC\Config;
use Workerman\Connection\TcpConnection;
use app\gateway\model\CodexCancellation;
use app\gateway\model\ResponsesProtocol;
use support\http\RequestCompression;

/** Inherit the native model for tool-launched Codex clients before browser admission. */
final class NativeCliRequest
{
    private const METADATA = 'x-codex-turn-metadata';

    /**
     * Resolve native lineage without trusting a parent ID supplied by a Responses client.
     * @param TcpConnection $connection Current direct Codex socket.
     * @param array $headers Original lowercase Workerman HTTP headers.
     * @param callable(?array):void $complete Receives the verified native model and effort, or null to retain routing.
     */
    public static function resolve(TcpConnection $connection, array $headers, callable $complete): void
    {
        $originator = $headers['originator'] ?? '';
        $metadata = self::metadata($headers[self::METADATA] ?? null);
        $thread = $metadata->thread_id ?? $headers['session-id'] ?? null;
        if (!is_string($originator) || preg_match('/\Acodex(?:[ _\/.\-]|\z)/i', $originator) !== 1
            || !is_string($headers['authorization'] ?? null) || $headers['authorization'] === ''
            || !is_string($thread) || !CodexCancellation::uuid($thread)
            || ($metadata->thread_source ?? null) === 'subagent') {
            // In-process collaboration already uses its own admission policy. A
            // parent's current model does not change a previously started Web child.
            $complete(null);
            return;
        }
        // A recorded desktop session already has a native launch source. Ephemeral
        // codex exec sessions have no row, even though their wire source is also "user".
        if (in_array(self::thread($thread)['source'] ?? '', ['vscode', 'app_server'], true)) {
            $complete(null);
            return;
        }
        CodexCliPeer::inspect($connection, static function (?string $parent) use ($thread, $complete): void {
            $complete($parent === null || $parent === $thread ? null : self::selection(self::thread($parent)));
        });
    }

    /**
     * Set the inherited model on a verified Codex request, preserving input, tool IDs and stream mode.
     * @param string $wire Original bounded request bytes, possibly compressed.
     * @param array $headers Original HTTP snapshot.
     * @param array{model:string,effort:?string} $selection Verified native parent selection.
     * @return ?array{body:string,headers:array} Decoded native request and its framing, or null for an invalid body.
     */
    public static function rewrite(string $wire, array $headers, array $selection): ?array
    {
        try {
            $raw = RequestCompression::decode($wire, (string) ($headers['content-encoding'] ?? ''), ResponsesProtocol::MAX_BODY_BYTES);
            $body = json_decode($raw, false, 128, JSON_THROW_ON_ERROR);
            if (!$body instanceof \stdClass || !is_string($body->model ?? null) || !str_starts_with($body->model, 'chatgpt-web/')) {
                return null;
            }
            $body->model = $selection['model'];
            if (isset($body->reasoning) && $body->reasoning instanceof \stdClass) {
                if ($selection['effort'] === null) unset($body->reasoning->effort);
                else $body->reasoning->effort = $selection['effort'];
            }
            $header = self::metadata($headers[self::METADATA] ?? null);
            if ($header !== null && isset($header->model)) {
                self::modelMetadata($header, $selection);
                $headers[self::METADATA] = json_encode($header, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            }
            if (($body->client_metadata ?? null) instanceof \stdClass) {
                $data = $body->client_metadata->{self::METADATA} ?? null;
                $turn = self::metadata($data);
                if ($turn !== null && isset($turn->model)) {
                    self::modelMetadata($turn, $selection);
                    $body->client_metadata->{self::METADATA} = is_string($data)
                        ? json_encode($turn, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) : $turn;
                }
            }
            unset($headers['content-encoding']);
            return ['body' => json_encode($body, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), 'headers' => $headers];
        } catch (\JsonException | \app\gateway\model\GatewayError) {
            return null;
        }
    }

    /** Keep the model attribution in Codex's existing request metadata consistent with the native request. */
    private static function modelMetadata(\stdClass $metadata, array $selection): void
    {
        $metadata->model = $selection['model'];
        if (isset($metadata->reasoning_effort)) $metadata->reasoning_effort = $selection['effort'];
    }

    /** Parse small Codex turn metadata from either representation without altering other attribution. */
    private static function metadata(mixed $metadata): ?\stdClass
    {
        if (is_string($metadata) && strlen($metadata) <= 8192) $metadata = json_decode($metadata, false, 32);
        return $metadata instanceof \stdClass ? $metadata : null;
    }

    /** Require an actual native OpenAI model persisted by Codex for the launching thread. */
    private static function selection(?array $parent): ?array
    {
        $model = $parent['model'] ?? '';
        if (($parent['model_provider'] ?? null) !== 'openai' || !is_string($model)
            || preg_match('/\A[A-Za-z0-9][A-Za-z0-9._-]{0,127}\z/', $model) !== 1) return null;
        $effort = $parent['reasoning_effort'] ?? null;
        return ['model' => $model, 'effort' => is_string($effort) && preg_match('/\A[a-z_]{1,32}\z/', $effort) === 1 ? $effort : null];
    }

    /** Look up one Codex-owned primary key read-only; never open the gateway database in the ingress worker. */
    private static function thread(string $id): ?array
    {
        $home = rtrim((string) Config::get('gateway', 'codex_home'), '/\\');
        if ($home === '' || !class_exists(\SQLite3::class)) return null;
        $literal = strtr($home, ['[' => '[[]', '*' => '[*]', '?' => '[?]']);
        $paths = array_filter(glob($literal . '/state_[0-9]*.sqlite', GLOB_NOESCAPE) ?: [],
            static fn(string $path): bool => preg_match('/\Astate_[0-9]+\.sqlite\z/', basename($path)) === 1);
        natsort($paths);
        $path = end($paths);
        if (!is_string($path) || !is_file($path)) return null;
        $db = null;
        try {
            $db = new \SQLite3($path, SQLITE3_OPEN_READONLY);
            $db->enableExceptions(true);
            $db->busyTimeout(50);
            $db->exec('PRAGMA query_only=ON');
            $statement = $db->prepare('SELECT source, model, model_provider, reasoning_effort FROM threads WHERE id = :id');
            $statement->bindValue(':id', $id, SQLITE3_TEXT);
            $result = $statement->execute();
            $row = $result->fetchArray(SQLITE3_ASSOC);
            $result->finalize();
            $statement->close();
            return is_array($row) ? $row : null;
        } catch (\Exception) {
            return null;
        } finally {
            if ($db !== null) $db->close();
        }
    }
}
