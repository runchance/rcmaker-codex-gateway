<?php
declare(strict_types=1);
namespace app\gateway\model;

use app\gateway\database\Schema;

/** Store exact response inputs once per task and keep frequently updated job rows small. */
final class ResponsePayload
{
    private const FIELDS = ['prompt'=>1, 'context_json'=>2, 'transport_context_json'=>4, 'tool_environment_json'=>8];
    private const INLINE_BYTES = 16384;
    private const CHUNK_BYTES = 65536;

    /** @return array The supplied write fields that must stay on the main job row. */
    public static function stateFields(array $fields): array
    {
        return array_diff_key($fields, self::FIELDS);
    }

    /**
     * Install a read-only projection on the framework connection after schema validation.
     * Selects reconstruct only the requested payloads, including byte-exact legacy inline values.
     * @return void
     * @throws \Throwable When the response storage schema is unavailable.
     */
    public static function installReadView(): void
    {
        $db = DB('medoo', 'sqlite');
        $columns = $db->query('PRAGMA main.table_info(gateway_response_jobs)')->fetchAll(\PDO::FETCH_ASSOC);
        $projection = ['j.rowid AS rowid'];
        foreach ($columns as $column) {
            $name = (string) $column['name'];
            if ($name === 'payload_storage_mask') continue;
            $quoted = '"' . str_replace('"', '""', $name) . '"';
            $field = self::FIELDS[$name] ?? null;
            if ($field === null) {
                $projection[] = 'j.' . $quoted;
                continue;
            }
            // A flagged value stores the length of the original string. Missing chunks must
            // fail the read instead of yielding partial history or an empty outgoing prompt.
            $projection[] = "CASE WHEN j.payload_storage_mask & {$field} = 0 THEN j.{$quoted}
                ELSE coalesce((SELECT CASE WHEN sum(length(part))=CAST(j.{$quoted} AS INTEGER)
                    THEN group_concat(part,'') END FROM (
                    SELECT c.body AS part FROM gateway_response_payload_refs r
                    JOIN gateway_response_payload_chunks c ON c.task_id=r.task_id AND c.digest=r.digest
                    WHERE r.response_id=j.id AND r.task_id=j.task_id AND r.field={$field} ORDER BY r.position
                )), json('missing response payload')) END AS {$quoted}";
        }
        $db->query('CREATE TEMP VIEW IF NOT EXISTS gateway_response_jobs_read AS SELECT '
            . implode(', ', $projection) . ' FROM main.gateway_response_jobs j')->closeCursor();
    }

    /**
     * Persist supplied payload fields within the caller's existing writer transaction.
     * The response row and its immutable task identity already exist in that transaction.
     * @param string $responseId Response whose large fields are being saved or replaced.
     * @param array $fields Only the payload fields that should change.
     * @return void
     * @throws GatewayError If the row or chunk references cannot be written atomically.
     */
    public static function saveUnlocked(string $responseId, array $fields): void
    {
        $fields = array_intersect_key($fields, self::FIELDS);
        if ($fields === []) return;
        $query = SDB(null, 'medoo', 'sqlite');
        $job = $query->table('gateway_response_jobs')->where('id', $responseId)->find('task_id,payload_storage_mask');
        if (!is_array($job)) throw self::unavailable();
        $task = (string) $job['task_id'];
        $mask = (int) $job['payload_storage_mask'];
        $db = DB('medoo', 'sqlite');
        foreach ($fields as $name => $value) {
            $field = self::FIELDS[$name];
            if (($mask & $field) !== 0) {
                $db->query('DELETE FROM gateway_response_payload_refs WHERE response_id=:id AND field=:field',
                    [':id'=>$responseId, ':field'=>$field])->closeCursor();
                $mask &= ~$field;
            }
            if ($task === '' || !is_string($value) || strlen($value) < self::INLINE_BYTES) continue;
            $length = strlen($value);
            // Most tool continuations append to the same recorded history. Fixed blocks
            // reuse the unchanged prefix without changing its bytes or depending on older jobs.
            for ($offset = 0, $position = 0; $offset < $length; $offset += self::CHUNK_BYTES, $position++) {
                $part = substr($value, $offset, self::CHUNK_BYTES);
                $digest = hash('sha256', $part);
                $db->query('INSERT INTO gateway_response_payload_chunks(task_id,digest,body)
                    VALUES(:task,:digest,CAST(:body AS BLOB)) ON CONFLICT(task_id,digest) DO NOTHING',
                    [':task'=>$task, ':digest'=>$digest, ':body'=>$part])->closeCursor();
                $db->query('INSERT INTO gateway_response_payload_refs(response_id,field,position,task_id,digest)
                    VALUES(:response,:field,:position,:task,:digest)',
                    [':response'=>$responseId, ':field'=>$field, ':position'=>$position, ':task'=>$task, ':digest'=>$digest])->closeCursor();
            }
            $fields[$name] = (string) $length;
            $mask |= $field;
        }
        $result = $query->table('gateway_response_jobs')->where('id', $responseId)->update($fields + ['payload_storage_mask'=>$mask]);
        if (!$result || $result->rowCount() !== 1) throw self::unavailable();
    }

    /**
     * Convert inline history in an explicitly stopped installation before SQLite VACUUM.
     * Individual commits preserve a restartable conversion if the command is interrupted.
     * @return int Number of relocated responses.
     * @throws GatewayError On unreadable response storage or a failed write.
     */
    public static function convertOffline(): int
    {
        $db = DB('medoo', 'sqlite');
        $cursor = 0;
        $converted = 0;
        $columns = implode(',', array_keys(self::FIELDS));
        while (true) {
            $rows = $db->query('SELECT rowid,id,' . $columns . ' FROM gateway_response_jobs
                WHERE rowid>:cursor AND task_id IS NOT NULL AND payload_storage_mask=0 ORDER BY rowid LIMIT 1',
                [':cursor'=>$cursor])->fetchAll(\PDO::FETCH_ASSOC);
            if ($rows === []) return $converted;
            $row = $rows[0];
            $cursor = (int) $row['rowid'];
            $large = array_filter(array_intersect_key($row, self::FIELDS),
                static fn(mixed $value): bool => is_string($value) && strlen($value) >= self::INLINE_BYTES);
            if ($large === []) continue;
            Schema::transaction(static fn() => self::saveUnlocked((string) $row['id'], $large), waitForWriter: false);
            $converted++;
        }
    }

    /** Report an atomic response payload write failure through the existing storage contract. */
    private static function unavailable(): GatewayError
    {
        return new GatewayError('storage_unavailable', 'Responses 历史正文无法保存。', 503);
    }
}
