<?php
declare(strict_types=1);
namespace app\gateway\model;

/** Same-document steering proofs; never changes checkpoint history or replays host actions. */
final class SteeringContext
{
    /**
     * Keep accepted host calls on their original capability until their exact receipts arrive.
     * @param array $spec Prepared native request, within the response reservation transaction.
     * @return array Ordinary receipt continuation with steering deferred, or the unchanged request.
     * @throws GatewayError If the existing call ledger cannot be read or the updates cannot be journaled.
     */
    public static function deferToolsUnlocked(array $spec): array
    {
        $messages = (array) ($spec['steering_messages'] ?? []);
        if ($messages === [] || empty($spec['previous_response_id'])) return $spec;
        $db = SDB(null, 'medoo', 'sqlite');
        $source = $db->table('gateway_response_jobs_read')->where('id', $spec['previous_response_id'])->find();
        if (!is_array($source) || empty($source['mcp_binding_id'])) return $spec;
        $settling = array_column((array) ($spec['tool_outputs'] ?? []), 'call_id');
        $rows = $db->table('gateway_tool_invocations')->where('binding_id', $source['mcp_binding_id'])
            ->where('status', 'IN', ['registered', 'delivered'])->select('call_id');
        if (!is_array($rows)) throw new GatewayError('storage_unavailable', '插话工具队列暂不可读取。', 503);
        if (array_diff(array_column($rows, 'call_id'), $settling) === []) return $spec;
        // A disconnected saved-chat lease cannot drain calls that never reached Codex.
        // Preserve this proven human revision so the broker can retire only those calls and
        // rotate the capability atomically. Live capabilities retain the existing wait contract.
        if (ToolBroker::canRecoverExpiredRegularRestartUnlocked($source, $spec)) return $spec;
        $updates = ['version' => 3, 'system' => [], 'messages' => $messages];
        if ($settling === []) {
            $spec['operational_context_source_response_id'] = $source['id'];
            $spec['operational_context_updates'] = $updates;
            $spec['steering_context_join'] = true;
            return $spec;
        }
        // This request must still return the next queued batch. Do not alias its identity to
        // the old batch, and do not mark the deferred human records as already attached.
        TaskLedger::queueOperationalContextUnlocked($source, $updates, $spec['request_hash'], null, false, true, false);
        if (!empty($spec['receipt_model_switch'])) {
            // Drain previously accepted batches under their physical source model. Keep
            // the human's next selection durable across receipt-only requests and restarts.
            $spec['budget']['deferred_model_selection'] = ['model' => $spec['model'],
                'reasoning_effort' => $spec['reasoning_effort'] ?? null,
                'browser_lease_key' => $spec['browser_lease_key'],
                'native_turn_id' => $spec['steering_native_turn_id'] ?? null];
            $spec['model'] = $source['model'];
            $spec['reasoning_effort'] = $source['reasoning_effort'];
            $spec['browser_lease_key'] = $source['browser_lease_key'];
            unset($spec['receipt_model_switch']);
        }
        $keys = array_fill_keys(array_map([ContextHistory::class, 'canonical'], $messages), true);
        foreach (['context_json', 'full_context_json', 'transport_context_json'] as $key) {
            if (empty($spec[$key])) continue;
            $context = json_decode($spec[$key], true, 128, JSON_THROW_ON_ERROR);
            $context['messages'] = array_values(array_filter($context['messages'],
                static fn(array $message): bool => !isset($keys[ContextHistory::canonical($message)])));
            $spec[$key] = ContextHistory::canonical($context);
        }
        $spec['prompt'] = ContextHistory::plainPrompt(json_decode($spec['context_json'], true, 128, JSON_THROW_ON_ERROR));
        $spec['steering_messages'] = [];
        unset($spec['steering_restart'], $spec['operational_context_event_ids']);
        return $spec;
    }

    /**
     * Pin the actual submitted source and build only its unseen suffix inside the reservation transaction.
     * Unsent consecutive steers accumulate against that source, not against an unsent predecessor.
     * Source-bound legacy mailbox ordering can be proved without changing the archived history.
     * @param array $spec Prepared request with complete durable history.
     * @return array Request with a destination-proven physical suffix and unchanged canonical history.
     * @throws GatewayError When the current document, history prefix or compaction scope is unproven.
     */
    public static function prepareUnlocked(array $spec): array
    {
        if (TaskWebChat::boundSpec($spec) !== null) return TaskWebChat::prepareContinuationUnlocked($spec);
        $db = SDB(null, 'medoo', 'sqlite');
        $source = $db->table('gateway_response_jobs_read')->where('id', (string) ($spec['stopped_source_response_id'] ?? $spec['previous_response_id']))->find();
        if (is_array($source) && self::isDelta($source) && empty($source['submit_intent_at'])) {
            $source = $db->table('gateway_response_jobs_read')->where('id', (string) $source['continuation_source_response_id'])->find();
        }
        $taskId = 'task_' . substr((string) $spec['task_key'], 0, 24);
        $surface = is_array($source) ? $db->table('gateway_browser_surfaces')->where('id', $source['surface_id'])->find() : null;
        $task = $db->table('gateway_tasks')->where('id', $taskId)->find();
        $epoch = is_array($surface) ? $db->table('gateway_task_epochs')->where('id', $surface['epoch_id'])->find() : null;
        $sameSelection = is_array($source) && $source['model'] === $spec['model']
            && $source['reasoning_effort'] === ($spec['reasoning_effort'] ?? null);
        if (!$sameSelection && (empty($spec['receipt_model_switch'])
            || empty(GatewaySettings::internal()['temporary_chat_reuse_on_model_switch']))) return $spec;
        if (is_array($source) && is_array($surface) && is_array($epoch) && is_array($task)
            && $source['task_id'] === $taskId && $source['operation_kind'] === 'response'
            && $sameSelection
            && $task['current_epoch_id'] === $epoch['id'] && $source['epoch_id'] === $epoch['id']
            && $epoch['status'] === 'active' && empty($source['submit_intent_at'])) {
            $submitted = $db->table('gateway_response_jobs')->where('surface_id', $surface['id'])
                ->where('submit_intent_at', '<>', null)->count();
            if (!is_numeric($submitted)) throw new GatewayError('storage_unavailable', '插话原页提交记录暂不可读取。', 503);
            if ((int) $submitted === 0) {
                if (ContextCompaction::retainedResumePage($source, $surface)) {
                    return self::preparePendingCheckpointUpdateUnlocked($spec, $source, $surface);
                }
                // Only a genuinely new document has no remote history before first submission.
                return $spec;
            }
        }
        if (!is_array($source) || !is_array($surface) || !is_array($epoch) || !is_array($task)
            || $source['task_id'] !== $taskId || $source['operation_kind'] !== 'response'
            || $surface['task_id'] !== $taskId || $epoch['task_id'] !== $taskId || $epoch['status'] !== 'active'
            || $task['current_epoch_id'] !== $epoch['id'] || $source['epoch_id'] !== $epoch['id']
            || !in_array($surface['status'], ['ready', 'busy'], true) || empty($surface['target_id'])
            || empty($source['submitted_document_nonce'])
            || $source['submitted_document_nonce'] !== $surface['document_nonce']) {
            // This is a preference for a healthy retained document, not a recovery veto.
            // Keep the already reconstructed full request for the existing ledger recovery
            // checks, capability rotation and old-page isolation below this preparation step.
            return $spec;
        }
        $anchor = $db->table('gateway_response_jobs_read')->where('surface_id', $surface['id'])
            ->where('epoch_id', $epoch['id'])->where('submitted_document_nonce', $surface['document_nonce'])
            ->where('submit_intent_at', '<>', null)->order([['rowid', 'DESC']])->limit(1)->find();
        if (!is_array($anchor) || empty($anchor['accepted_at']) || $anchor['operation_kind'] !== 'response'
            || $anchor['model'] !== $source['model'] || $anchor['task_id'] !== $taskId) {
            return $spec;
        }
        $temporarySwitch = $sameSelection ? null : TaskWebChat::temporarySwitchProofUnlocked($spec, $source, $surface);
        if (!$sameSelection && $temporarySwitch === null) return $spec;
        if (!empty($spec['stopped_source_response_id']) && !empty($source['mcp_binding_id'])) {
            $unsettled = $db->table('gateway_tool_invocations')->where('binding_id', $source['mcp_binding_id'])
                ->where('status', 'IN', ['registered', 'delivered', 'unknown'])->count();
            if ($unsettled === false || $unsettled === null || (int) $unsettled > 0) {
                throw new GatewayError('tool_outcome_pending', '停止前仍有未确认的工具结果，不能继续发送。', 409);
            }
        }
        $prior = json_decode((string) $source['context_json'], true, 128, JSON_THROW_ON_ERROR);
        $full = json_decode((string) $spec['full_context_json'], true, 128, JSON_THROW_ON_ERROR);
        $known = (array) ($prior['messages'] ?? []);
        $systems = (array) ($prior['system'] ?? []);
        $receiptSuffix = null;
        if (ContextHistory::nativeMessageHistoryCanonical(array_slice($full['messages'], 0, count($known)))
            !== ContextHistory::nativeMessageHistoryCanonical($known)
            || ContextHistory::canonical(array_slice($full['system'], 0, count($systems))) !== ContextHistory::canonical($systems)) {
            // Old mailbox receipt rounds can contain the same exact records in their
            // Web grouping. Reuse only the source-bound journal proof, in both chat modes.
            $restored = ContextHistory::legacyMailboxReceiptPrefixUnlocked($source, $prior, $full,
                !empty($spec['native_responses_lite']));
            if ($restored !== null) {
                $known = $restored['messages'];
            } else {
                $receiptSuffix = $spec['receipt_steering_suffix'] ?? null;
                // There is no need to infer a suffix from the old transcript when the exact
                // current batch already identifies the new instructions. The broker below
                // still verifies each result before it can retire the original tool wait.
                if (empty($spec['steering_restart']) || empty($spec['tool_outputs']) || empty($spec['steering_messages'])
                    || $source['id'] !== ($spec['previous_response_id'] ?? null)
                    || $source['id'] !== ($receiptSuffix['source_response_id'] ?? null)) {
                    throw new GatewayError('steering_history_mismatch', '插话历史与原页不一致；未发送增量或全量上下文。', 409);
                }
            }
        }
        // A completed receipt can still be waiting for MCP delivery when steering wins the race.
        // Include its original call/result records, with exact text/image content, before the new suffix.
        $pendingIds = [];
        if (!empty($source['mcp_binding_id'])) {
            $rows = $db->table('gateway_tool_invocations')->where('binding_id', $source['mcp_binding_id'])
                ->where('status', 'completed')->where('result_delivered_at', null)->select();
            if (!is_array($rows)) throw new GatewayError('storage_unavailable', '插话工具回执暂不可读取。', 503);
            $pendingIds = array_fill_keys(array_column($rows, 'call_id'), true);
        }
        $pending = array_values(array_filter($known, static fn(array $record): bool =>
            isset($pendingIds[(string) ($record['call_id'] ?? '')])));
        $delta = ['version' => $full['version'], 'system' => $receiptSuffix['system'] ?? array_slice($full['system'], count($systems)),
            'messages' => array_merge($pending, $receiptSuffix['messages'] ?? array_slice($full['messages'], count($known)))];
        $binding = !empty($source['mcp_binding_id'])
            ? $db->table('gateway_mcp_bindings')->where('id', $source['mcp_binding_id'])->find() : null;
        $proof = ['mode' => 'exact_prefix', 'steering' => true, 'request_hash' => $spec['request_hash'],
            'previous_context_sha256' => hash('sha256', (string) $source['context_json']),
            'source_response_id' => $source['id'], 'source_surface_id' => $surface['id'],
            'source_epoch_id' => $epoch['id'], 'source_document_nonce' => $surface['document_nonce'],
            'source_target_id' => $surface['target_id'],
            'witness_response_id' => $anchor['id'],
            'connector_name' => is_array($binding) && !empty($binding['sent_at']) && !empty($binding['started_at'])
                ? (string) $binding['connector_name'] : '',
            'current_tool_environment_sha256' => $spec['tool_environment_hash'] ?? null];
        $delta['continuation'] = $proof;
        $spec['steering_delta'] = true;
        $spec['budget']['steering_delta'] = $proof;
        if ($temporarySwitch !== null) $spec['budget']['temporary_model_switch'] = $temporarySwitch;
        $spec['context_json'] = $spec['transport_context_json'] = ContextHistory::canonical($delta);
        $spec['continuation_source_response_id'] = $source['id'];
        $spec['compaction_epoch'] = $epoch['compaction_epoch'];
        if ($temporarySwitch === null) $spec['browser_lease_key'] = $surface['lease_key'];
        $spec['prompt'] = ContextHistory::plainPrompt($delta);
        return $spec;
    }

    /**
     * Coalesce human updates before a proven checkpoint resume's first Web submission.
     * The new logical surface already owns the old document; zero new submissions is not an empty chat.
     * Caller has verified task/model/epoch and the existing retained checkpoint-page proof.
     * @return array Same-page checkpoint transport, retaining every unsent human requirement.
     * @throws GatewayError On changed history or any already accepted host/MCP work.
     */
    private static function preparePendingCheckpointUpdateUnlocked(array $spec, array $source, array $surface): array
    {
        $db = SDB(null,'medoo','sqlite');
        if (!empty($source['mcp_binding_id'])) {
            $binding = $db->table('gateway_mcp_bindings')->where('id',$source['mcp_binding_id'])->find('status,sent_at,started_at');
            $calls = $db->table('gateway_tool_invocations')->where('binding_id',$source['mcp_binding_id'])->count();
            $activities = $db->table('gateway_mcp_activities')->where('binding_id',$source['mcp_binding_id'])->count();
            if (!is_numeric($calls) || !is_numeric($activities)) throw new GatewayError('storage_unavailable','Pending checkpoint tools could not be read.',503);
            if (!is_array($binding) || $binding['status'] !== 'awaiting_start' || $binding['sent_at'] !== null
                || $binding['started_at'] !== null || (int)$calls !== 0 || (int)$activities !== 0) {
                throw new GatewayError('tool_outcome_pending','The pending checkpoint resume already has accepted tool activity.',409);
            }
        }
        $known = json_decode($source['context_json'],true,128,JSON_THROW_ON_ERROR);
        $full = json_decode($spec['full_context_json'],true,128,JSON_THROW_ON_ERROR);
        $physical = json_decode($source['transport_context_json'],true,128,JSON_THROW_ON_ERROR);
        if (!is_array($physical) || !is_array($physical['messages'] ?? null)
            || ContextHistory::nativeMessageHistoryCanonical(array_slice($full['messages'],0,count($known['messages'])))
                !== ContextHistory::nativeMessageHistoryCanonical($known['messages'])
            || ContextHistory::canonical(array_slice($full['system'],0,count($known['system']))) !== ContextHistory::canonical($known['system'])) {
            throw new GatewayError('steering_history_mismatch','The pending checkpoint history changed; no Web message was sent.',409);
        }
        $physical['messages'] = array_merge($physical['messages'],array_slice($full['messages'],count($known['messages'])));
        $physical['system'] = array_merge($physical['system'],array_slice($full['system'],count($known['system'])));
        $physical['continuation']['current_tool_environment_sha256'] = $spec['tool_environment_hash'];
        $budget = json_decode($source['budget_json'],true,128,JSON_THROW_ON_ERROR);
        $spec['budget']['postcompact_page'] = array_replace($budget['postcompact_page'],['request_hash'=>$spec['request_hash']]);
        // Use the existing same-page reservation flag, but keep the checkpoint proof as the
        // persisted transport type. The worker resumes the checkpoint rather than stopping an unsent message.
        $spec['steering_delta'] = true;
        $spec['postcompact_user_input'] = true;
        $spec['context_json'] = $spec['transport_context_json'] = ContextHistory::canonical($physical);
        $spec['continuation_source_response_id'] = $source['continuation_source_response_id'];
        $spec['compaction_epoch'] = $source['compaction_epoch'];
        $spec['browser_lease_key'] = $surface['lease_key'];
        $spec['prompt'] = ContextHistory::plainPrompt($physical);
        return $spec;
    }

    /**
     * True only for the physical steering job; inherited tool-round budgets cannot impersonate it.
     * @param array $job Stored or decoded response job. @return bool Whether its own identity matches the proof.
     */
    public static function isDelta(array $job): bool
    {
        $budget = $job['budget'] ?? json_decode((string) ($job['budget_json'] ?? '{}'), true, 128, JSON_THROW_ON_ERROR);
        $proof = $budget['steering_delta'] ?? [];
        return !empty($proof['steering']) && ($proof['request_hash'] ?? null) === ($job['request_hash'] ?? '')
            && ($proof['source_response_id'] ?? '') === ($job['continuation_source_response_id'] ?? null);
    }

    /** Identify the exact opt-in physical send, including after a browser-worker restart. */
    public static function liveSendMarker(array $job): string
    {
        if (($job['operation_kind'] ?? '') !== 'response' || !self::isDelta($job)) return '';
        $budget = $job['budget'] ?? json_decode((string) ($job['budget_json'] ?? '{}'), true, 128, JSON_THROW_ON_ERROR);
        return !empty($budget['steering_delta']['live_send'])
            ? '<rcmaker_steering_binding>' . $job['id'] . '</rcmaker_steering_binding>' : '';
    }

    /**
     * Verify the pinned physical source again after worker reattachment, never borrowing another epoch.
     * @param array $job Steering response. @param array $surface Current destination ledger row.
     * @return bool Whether document, source history and active epoch still match.
     */
    public static function retained(array $job, array $surface): bool
    {
        if (!self::isDelta($job)) return false;
        $budget = $job['budget'] ?? json_decode($job['budget_json'], true, 128, JSON_THROW_ON_ERROR);
        $proof = $budget['steering_delta'];
        if ((!empty($proof['regular_conversation_id']) && TaskWebChat::retained($job, $surface))
            || TaskWebChat::retainedTemporaryModelSwitch($job, $surface)) {
            $source = SDB(null, 'medoo', 'sqlite')->table('gateway_response_jobs_read')->where('id', $proof['source_response_id'])->find('task_id,context_json');
            return is_array($source) && $source['task_id'] === $job['task_id']
                && hash_equals($proof['previous_context_sha256'], hash('sha256', (string) $source['context_json']));
        }
        $db = SDB(null, 'medoo', 'sqlite');
        $source = $db->table('gateway_response_jobs_read')->where('id', $proof['source_response_id'])->find();
        $task = $db->table('gateway_tasks')->where('id', $job['task_id'])->find();
        return is_array($source) && is_array($task) && $source['operation_kind'] === 'response'
            && $source['task_id'] === $job['task_id'] && $source['epoch_id'] === $job['epoch_id']
            && $source['surface_id'] === $surface['id'] && $proof['source_surface_id'] === $surface['id']
            && $proof['source_epoch_id'] === $surface['epoch_id'] && $task['current_epoch_id'] === $surface['epoch_id']
            && $proof['source_target_id'] === $surface['target_id']
            && in_array($surface['status'], ['ready', 'busy'], true)
            && $proof['source_document_nonce'] === $surface['document_nonce']
            && $source['submitted_document_nonce'] === $surface['document_nonce']
            && hash_equals($proof['previous_context_sha256'], hash('sha256', (string) $source['context_json']));
    }
}
