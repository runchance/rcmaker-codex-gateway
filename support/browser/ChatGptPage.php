<?php
declare(strict_types=1);
namespace support\browser;

/** ChatGPT DOM adapter expressions. No browser is created here; BrowserRuntime executes these over its owned CDP session. */
final class ChatGptPage
{
    private const COMPOSER = '[data-testid="prompt-textarea"],#prompt-textarea,[contenteditable="true"][data-lexical-editor="true"],[data-chatgpt-composer] [contenteditable="true"][role="textbox"]';
    private const USER = '[data-testid^="conversation-turn-"][data-turn="user"],[data-testid^="conversation-turn-"][data-message-author-role="user"],[data-testid^="conversation-turn-"]:has([data-message-author-role="user"]),[data-content-search-unit-key$=":user"],[data-turn-key]:has([data-user-message-bubble])';
    private const ASSISTANT = '[data-testid^="conversation-turn-"][data-turn="assistant"],[data-testid^="conversation-turn-"][data-message-author-role="assistant"],[data-testid^="conversation-turn-"]:has([data-message-author-role="assistant"]),[data-content-search-unit-key$=":assistant"],[data-turn-key]:has([data-conversation-role="assistant"],[data-chatgpt-agent-turn-start])';
    // The current ChatGPT composer exposes its reasoning picker through an accessible name
    // instead of the former data-tone/data-testid markers. Keep each selector exact so other
    // menus in the composer cannot be mistaken for a model control.
    private const EFFORT_CONTROL = 'button[aria-haspopup="menu"][data-tone="neutral"],button[data-testid="model-switcher-dropdown-button"][aria-haspopup="menu"],button[data-codex-intelligence-trigger="true"][data-composer-navigation-target="reasoning"][aria-haspopup="menu"],button[aria-haspopup="menu"][aria-label="选择 ChatGPT 模型"],button[aria-haspopup="menu"][aria-label="Choose ChatGPT model"]';
    private const EFFORT_MENU = '[data-testid="composer-intelligence-picker-content"],[role="menu"],[role="group"]';
    private const EFFORT_SLIDER_CONTAINER = '[data-model-reasoning-effort-slider],[data-model-picker-power-slider],[role="menuitem"][data-reasoning-slider][aria-label="强度"],[role="menuitem"][data-reasoning-slider][aria-label="Reasoning effort"]';
    private const CONNECTOR_SELECTION_SCRIPT = <<<'JS'
const pills=[...composer.querySelectorAll('[data-id^="plugin:"],[app-mention-path^="app://"],[data-prompt-link-href^="app://"]')];
const controls=pills.filter(el=>
    visible(el)&&(el.hasAttribute('data-keyword')?String(el.getAttribute('data-keyword')||'')===name:
        String(el.getAttribute('app-mention-display-name')||'')===name
        &&el.getAttribute('app-mention-path')===el.getAttribute('data-prompt-link-href')));
const selected=controls.length===1&&pills.length===1;
JS;
    private const CONNECTOR_PROMPT_SCRIPT = <<<'JS'
const clone=composer.cloneNode(true);clone.querySelectorAll('[data-id^="plugin:"][data-keyword],[app-mention-path^="app://"][app-mention-display-name][data-prompt-link-href^="app://"],[data-inline-selection-pill-cursor-target]').forEach(el=>el.remove());
const body=('value'in clone?String(clone.value||''):[...clone.childNodes].map(node=>String(node.textContent||'')).join('\n'));
const text=body.replace(/\u00a0/g,' ').replace(/^\s+/,'');
JS;

    /** Build the isolated Temporary Chat URL on the configured ChatGPT origin. */
    public static function temporaryChatUrl(string $modelUrl): string
    {
        $parts = parse_url($modelUrl);
        if (!$parts || !in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)
            || trim((string) ($parts['host'] ?? '')) === '') {
            return 'https://chatgpt.com/?temporary-chat=true';
        }
        $origin = strtolower((string) $parts['scheme']) . '://' . (string) $parts['host'];
        if (isset($parts['port'])) $origin .= ':' . (int) $parts['port'];
        return $origin . '/?temporary-chat=true';
    }

    /**
     * Read a fresh account/workspace fingerprint without exporting raw identity or credentials.
     * @return string Async same-origin expression with a private fingerprint or safe failure classification, never credentials.
     */
    public static function accountFingerprintExpression(): string
    {
        return <<<'JS'
(async()=>{
 const started=performance.now();let status=0,retryAfter=0;
 const failure=reason=>({verified:false,reason,http_status:status,retry_after_seconds:retryAfter,elapsed_ms:Math.round(performance.now()-started)});
 try{
  const response=await fetch('/api/auth/session',{credentials:'same-origin',cache:'no-store',redirect:'error',signal:AbortSignal.timeout(15000)});
  status=response.status;
  const retryHeader=response.headers.get('Retry-After');
  if(retryHeader&&/^\d+$/.test(retryHeader))retryAfter=Math.min(900,Number(retryHeader));
  if(new URL(response.url).origin!==location.origin)return failure('wrong_origin');
  if(!response.ok)return failure('http_error');
  let session;try{session=await response.json()}catch{return failure('invalid_json')}
  if(!session||typeof session!=='object'||Array.isArray(session)||session.error)return failure('invalid_session');
  if(Object.keys(session).length===0)return failure('session_missing');
  if(session.expires&&Date.parse(session.expires)<=Date.now())return failure('expired_session');
  const id=session.user?.id,account=session.account?.id;
  if([id,account].some(v=>typeof v!=='string'||!v||v.length>256))return failure('identity_unavailable');
  const digest=await crypto.subtle.digest('SHA-256',new TextEncoder().encode(id+'\0'+account));
  return {verified:true,account_key:[...new Uint8Array(digest)].map(v=>v.toString(16).padStart(2,'0')).join('')};
 }catch(error){return failure(['TimeoutError','AbortError'].includes(error?.name)?'request_timeout':'request_failed');}
})()
JS;
    }

    /**
     * Build a new ordinary chat or the exact saved UUID route on the configured origin.
     * @param string $modelUrl Configured provider URL, used only for its validated origin.
     * @param string|null $conversationId Saved canonical UUID, or null for a new ordinary chat.
     * @return string Ordinary root or exact saved conversation URL.
     * @throws \InvalidArgumentException If the supplied conversation identity is not a UUID.
     */
    public static function regularChatUrl(string $modelUrl, ?string $conversationId = null): string
    {
        $root = explode('?', self::temporaryChatUrl($modelUrl), 2)[0];
        if ($conversationId === null || $conversationId === '') return $root;
        if (preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/iD', $conversationId) !== 1) {
            throw new \InvalidArgumentException('Invalid saved Web conversation identity.');
        }
        return $root . 'c/' . strtolower($conversationId);
    }

    /**
     * Extract only a persistent ordinary UUID, excluding temporary, local and foreign routes.
     * @param string $url Observed page URL. @param string $modelUrl Configured provider origin.
     * @return string|null Lowercase UUID, or null until a valid persistent route is observed.
     */
    public static function regularConversationId(string $url, string $modelUrl): ?string
    {
        if (!self::isRegularChatUrl($url, $modelUrl)) return null;
        return preg_match('~^/c/([0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12})$~iD',
            (string) parse_url($url, PHP_URL_PATH), $match) === 1 ? strtolower($match[1]) : null;
    }

    /**
     * Check the configured origin, absence of a temporary flag, and an ordinary root/UUID route.
     * @param string $url Observed page URL. @param string $modelUrl Configured provider origin.
     * @return bool A local SPA UUID is allowed while waiting for its persistent route to settle.
     */
    public static function isRegularChatUrl(string $url, string $modelUrl): bool
    {
        $actual = parse_url($url); $expected = parse_url(self::regularChatUrl($modelUrl));
        if (!$actual || !$expected || isset($actual['user']) || isset($actual['pass'])
            || strtolower((string) ($actual['scheme'] ?? '')) !== strtolower((string) ($expected['scheme'] ?? ''))
            || strtolower((string) ($actual['host'] ?? '')) !== strtolower((string) ($expected['host'] ?? ''))
            || (int) ($actual['port'] ?? 0) !== (int) ($expected['port'] ?? 0)) return false;
        foreach (explode('&', (string) ($actual['query'] ?? '')) as $part) {
            if (urldecode(explode('=', $part, 2)[0]) === 'temporary-chat') return false;
        }
        return preg_match('~^(?:/|/c/(?:local-chatgpt%3a)?[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12})$~iD',
            (string) ($actual['path'] ?? '/')) === 1;
    }

    /**
     * Match the task's pinned mode without adopting a different saved ordinary conversation.
     * @param string $url Observed page URL. @param string $modelUrl Configured provider origin.
     * @param string $mode Pinned temporary or regular mode.
     * @param string|null $conversationId Saved ordinary UUID, or null before first verified binding.
     * @return bool Whether this route matches the task's current page policy.
     */
    public static function isTaskChatUrl(string $url, string $modelUrl, string $mode = 'temporary', ?string $conversationId = null): bool
    {
        if ($mode === 'temporary') return self::isTemporaryChatUrl($url, $modelUrl);
        if ($mode !== 'regular' || !self::isRegularChatUrl($url, $modelUrl)) return false;
        return !$conversationId || self::regularConversationId($url, $modelUrl) === $conversationId;
    }

    /**
     * Match a blank new-chat root or an existing task's exact saved ordinary conversation.
     * @param string $url Observed page URL. @param string $modelUrl Configured provider origin.
     * @param string $mode Pinned temporary or regular mode.
     * @param string|null $conversationId Saved ordinary UUID, or null before first verified binding.
     * @return bool Whether this route is an allowed starting destination for the task.
     */
    public static function isTaskChatStartUrl(string $url, string $modelUrl, string $mode = 'temporary', ?string $conversationId = null): bool
    {
        return self::isTaskChatUrl($url, $modelUrl, $mode, $conversationId)
            && ($mode === 'regular' && $conversationId ? true : (parse_url($url, PHP_URL_PATH) ?: '/') === '/');
    }

    /**
     * Recognize explicit Temporary Chat routes on the configured origin, including SPA local IDs.
     * A local conversation can remain in use while native tools run; elapsed time does not revoke
     * its explicit temporary-chat flag. Ordinary chats and missing/conflicting flags stay rejected.
     * @param string $url Observed page URL.
     * @param string $modelUrl Configured ChatGPT origin.
     * @return bool Whether the exact root or UUID conversation route has one true temporary flag.
     */
    public static function isTemporaryChatUrl(string $url, string $modelUrl): bool
    {
        $actual = parse_url($url);
        $expected = parse_url(self::temporaryChatUrl($modelUrl));
        if (!$actual || !$expected) return false;
        if (strtolower((string) ($actual['scheme'] ?? '')) !== strtolower((string) ($expected['scheme'] ?? ''))
            || strtolower((string) ($actual['host'] ?? '')) !== strtolower((string) ($expected['host'] ?? ''))
            || (int) ($actual['port'] ?? 0) !== (int) ($expected['port'] ?? 0)) {
            return false;
        }
        $path = (string) ($actual['path'] ?? '/');
        if ($path !== '/' && preg_match('~^/c/(?:local-chatgpt%3a)?[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$~i', $path) !== 1) return false;
        $temporaryValues = [];
        foreach (explode('&', (string) ($actual['query'] ?? '')) as $part) {
            [$key, $value] = array_pad(explode('=', $part, 2), 2, '');
            if (urldecode($key) === 'temporary-chat') $temporaryValues[] = urldecode($value);
        }
        return $temporaryValues === ['true'];
    }

    /** A fresh task must prove the blank Temporary Chat root before its first submit. */
    public static function isTemporaryChatStartUrl(string $url, string $modelUrl): bool
    {
        return (string) (parse_url($url, PHP_URL_PATH) ?: '/') === '/'
            && self::isTemporaryChatUrl($url, $modelUrl);
    }

    /** A post-submit SPA route whose explicit Temporary Chat flag is not confirmed yet. */
    public static function isTemporaryChatNavigationUrl(string $url, string $modelUrl): bool
    {
        $actual = parse_url($url);
        $expected = parse_url(self::temporaryChatUrl($modelUrl));
        if (!$actual || !$expected || self::isTemporaryChatUrl($url, $modelUrl)
            || strtolower((string)($actual['scheme'] ?? '')) !== strtolower((string)($expected['scheme'] ?? ''))
            || strtolower((string)($actual['host'] ?? '')) !== strtolower((string)($expected['host'] ?? ''))
            || (int)($actual['port'] ?? 0) !== (int)($expected['port'] ?? 0)) return false;
        return preg_match('~^/c/(?:local-chatgpt%3a)?[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$~i',
            (string)($actual['path'] ?? '')) === 1;
    }

    /** True only for ChatGPT backend API traffic on the configured model origin. */
    public static function isBackendUrl(string $url, string $modelUrl): bool
    {
        $actual = parse_url($url);
        $expected = parse_url(self::temporaryChatUrl($modelUrl));
        if (!$actual || !$expected) return false;
        if (strtolower((string) ($actual['scheme'] ?? '')) !== strtolower((string) ($expected['scheme'] ?? ''))
            || strtolower((string) ($actual['host'] ?? '')) !== strtolower((string) ($expected['host'] ?? ''))
            || (int) ($actual['port'] ?? 0) !== (int) ($expected['port'] ?? 0)) {
            return false;
        }
        return str_starts_with((string) ($actual['path'] ?? ''), '/backend-api/');
    }

    /** Match only a pinned chat's natural load endpoint; never another chat or a submission endpoint. */
    public static function isSavedChatLoadUrl(string $url, string $conversationId, string $modelUrl): bool
    {
        if (!self::isBackendUrl($url, $modelUrl)) return false;
        $path = (string) (parse_url($url, PHP_URL_PATH) ?: '');
        return in_array($path, ['/backend-api/conversation/' . $conversationId,
            '/backend-api/conversations/' . $conversationId], true);
    }

    /**
     * Read saved-chat readiness, its natural load status and its native limit screen.
     * @param string $conversationId Task's pinned UUID. @return string Read-only DOM expression.
     */
    public static function savedChatLoadExpression(string $conversationId): string
    {
        $paths = json_encode(['/backend-api/conversation/' . $conversationId,
            '/backend-api/conversations/' . $conversationId], JSON_THROW_ON_ERROR);
        return self::wrap(str_replace('__CHAT_HISTORY_PATHS__', $paths, <<<'JS'
const historyPaths=__CHAT_HISTORY_PATHS__;
const latestHistoryLoad=performance.getEntriesByType('resource').filter(entry=>{
    try {
        const url=new URL(entry.name);
        return url.origin===location.origin&&historyPaths.includes(url.pathname);
    } catch (_) { return false; }
}).sort((a,b)=>a.startTime-b.startTime).at(-1);
const editorReady=!!visibleOne(COMPOSER),generationRunning=!!generationStop();
const main=document.querySelector('main');
let loadLimited=false;
if(main&&document.readyState==='complete'&&!editorReady&&!generationRunning
    &&!document.querySelector(USER+','+ASSISTANT+',[data-message-author-role]')&&!generationStopConfirmation().present){
    // The site's conversation error view has its own retry control, outside messages.
    const label=el=>String(el.innerText||el.getAttribute('aria-label')||'').replace(/\s+/g,' ').trim();
    const retries=[...main.querySelectorAll('button')].filter(button=>modelRendered(button)&&!button.disabled
        &&button.getAttribute('aria-disabled')!=='true'&&/^(Try again|Retry|再试一次|重试)$/i.test(label(button)));
    if(retries.length===1){
        const action=label(retries[0]);
        const notice=/^(?:A temporary limit is preventing this chat from loading\. Try again later\.?|由于受到临时限制[，,]此聊天暂时无法加载[。.]\s*请稍后重试[。.]?)$/i;
        for(let node=retries[0].parentElement;node&&node!==main;node=node.parentElement){
            const text=label(node);
            if(text.endsWith(action)&&notice.test(text.slice(0,-action.length).trim())){loadLimited=true;break;}
        }
    }
}
return {url:String(location.href||''),editor_ready:editorReady,generation_running:generationRunning,
    document_id:String(performance.timeOrigin),http_status:latestHistoryLoad?.responseStatus||0,
    load_end_ms:latestHistoryLoad?.responseEnd||0,load_limited:loadLimited};
JS));
    }

    /** Recognize ChatGPT's explicit Cloudflare backend challenge without guessing from page text. */
    public static function isBackendSecurityChallenge(string $url, int $status, array $headers, string $modelUrl): bool
    {
        if ($status !== 403 || !self::isBackendUrl($url, $modelUrl)) return false;
        foreach ($headers as $name => $rawValues) {
            if (strtolower((string) $name) !== 'cf-mitigated') continue;
            $values = is_array($rawValues) ? $rawValues : [$rawValues];
            foreach ($values as $rawValue) {
                foreach (explode(',', (string) $rawValue) as $value) {
                    if (strtolower(trim($value)) === 'challenge') return true;
                }
            }
        }
        return false;
    }

    /** Match a conversation POST rejection that still needs renderer classification. */
    public static function isBackendMessageTooLarge(string $url, int $status, string $modelUrl, bool $steering = false): bool
    {
        if ($status !== 413 || !self::isBackendUrl($url, $modelUrl)) return false;
        $path = (string) (parse_url($url, PHP_URL_PATH) ?: '');
        return in_array($path, ['/backend-api/f/conversation', '/backend-api/conversation'], true)
            || ($steering && $path === '/backend-api/f/steer_turn');
    }

    /** Only the owned main frame's actual conversation POST can classify this submission. */
    public static function isConversationSubmission(array $params, string $mainFrame, string $modelUrl, bool $steering = false): bool
    {
        $request = (array) ($params['request'] ?? []);
        $url = (string) ($request['url'] ?? '');
        $path = parse_url($url, PHP_URL_PATH);
        return $mainFrame !== '' && ($params['frameId'] ?? '') === $mainFrame
            && ($request['method'] ?? '') === 'POST' && self::isBackendUrl($url, $modelUrl)
            && (in_array($path, ['/backend-api/f/conversation','/backend-api/conversation'], true)
                || ($steering && $path === '/backend-api/f/steer_turn'));
    }

    /** A task send is the current main frame's exact new user-message request. */
    public static function isTaskUserMessageSubmission(array $params, string $mainFrame,
        string $modelUrl, string $postData, string $currentToken, bool $steering = false): bool
    {
        if (!self::isConversationSubmission($params, $mainFrame, $modelUrl, $steering)
            || (!$steering && parse_url((string) ($params['request']['url'] ?? ''), PHP_URL_PATH) !== '/backend-api/f/conversation')
            || preg_match('/\Aturn_[A-Za-z0-9_-]{32}\z/D', $currentToken) !== 1) return false;
        return self::submissionHasUserWitness($postData, $currentToken);
    }

    /** Accept network status for a live revision only when its own unique draft was posted. */
    public static function isLiveSteeringSubmission(array $params, string $mainFrame, string $modelUrl, string $marker): bool
    {
        $postData = $params['request']['postData'] ?? null;
        return $marker !== '' && is_string($postData)
            && self::isConversationSubmission($params, $mainFrame, $modelUrl, true)
            && self::submissionHasUserWitness($postData, $marker);
    }

    private static function submissionHasUserWitness(string $postData, string $witness): bool
    {
        if (strlen($postData) > 4194304) return false;
        $body = json_decode($postData, true, 64);
        if (!is_array($body) || ($body['action'] ?? null) !== 'next') return false;
        $messages = $body['messages'] ?? null;
        if (!is_array($messages) || !array_is_list($messages) || $messages === []) return false;
        $message = $messages[count($messages) - 1];
        if (!is_array($message) || ($message['author']['role'] ?? null) !== 'user') return false;
        $parts = $message['content']['parts'] ?? null;
        return is_array($parts) && array_is_list($parts)
            && count(array_filter($parts, static fn(mixed $part): bool => is_string($part)
                && str_contains($part, $witness))) > 0;
    }

    /** Parse top-level upstream errors, including a rejected HTTP-200 SSE; never model-authored text. */
    public static function submissionSizeError(string $body): ?string
    {
        if (strlen($body) > 4194304) return null;
        $errorCode = static function (mixed $value): ?string {
            if (!is_array($value)) return null;
            if (($value['detail']['code'] ?? '') === 'message_length_exceeds_limit') return 'message_length_exceeds_limit';
            if (($value['detail']['code'] ?? '') === 'input_too_large'
                && ($value['detail']['type'] ?? '') === 'last_user_message') return 'input_too_large/last_user_message';
            if (($value['error_code'] ?? '') === 'input_too_large'
                && ($value['error_reason'] ?? '') === 'last_user_message' && is_string($value['error'] ?? null)) return 'input_too_large/last_user_message';
            return null;
        };
        $code = $errorCode(json_decode($body, true));
        if ($code !== null) return $code;
        foreach (explode("\n", $body) as $line) {
            if (!str_starts_with($line, 'data:')) continue;
            $code = $errorCode(json_decode(trim(substr($line, 5)), true));
            if ($code !== null) return $code;
        }
        return null;
    }

    /**
     * Only text observed in two consecutive content-bearing DOM snapshots is safe to stream.
     * null means there is not enough evidence yet (for example a transient empty Markdown shell).
     */
    public static function stableMarkdownPrefix(?string $previous, bool $previousHasContent, string $current, bool $currentHasContent): ?string
    {
        if ($previous === null || !$previousHasContent || !$currentHasContent) return null;
        $limit = min(strlen($previous), strlen($current));
        $length = 0;
        while ($length < $limit && $previous[$length] === $current[$length]) $length++;
        while ($length > 0 && preg_match('//u', substr($previous, 0, $length)) !== 1) $length--;
        return substr($previous, 0, $length);
    }

    /**
     * Project the current assistant Markdown into the current Responses round after a tool boundary.
     *
     * ChatGPT may either append the post-tool answer after the pre-tool browser snapshot or replace
     * that temporary snapshot entirely. Both are valid UI transitions. The boundary is therefore an
     * observation marker, not an immutable Responses text prefix.
     *
     * @return array{markdown:string,boundary_replaced:bool}
     */
    public static function markdownAfterToolBoundary(string $current, string $boundary): array
    {
        if ($boundary === '') return ['markdown' => $current, 'boundary_replaced' => false];
        if (str_starts_with($current, $boundary)) {
            return ['markdown' => substr($current, strlen($boundary)), 'boundary_replaced' => false];
        }
        return ['markdown' => $current, 'boundary_replaced' => true];
    }

    public static function capabilityExpression(): string
    {
        return self::wrap(<<<'JS'
const composer=visibleOne(COMPOSER);
const form=composer?.closest('form')||null;
const stop=generationStop();
const authHost=location.hostname==='auth.openai.com'||location.hostname==='auth0.openai.com';
const login=authHost||[...document.querySelectorAll('a[href*="/auth/login"],a[href*="auth.openai.com"],button')].some(el=>visible(el)&&/^(log in|sign in|登录|登入|登录或注册|log in or sign up)$/i.test((el.textContent||'').trim()));
let model=form?.querySelector('button[data-testid="model-switcher-dropdown-button"]')||document.querySelector('button[data-testid="model-switcher-dropdown-button"]');
if(model&&!visible(model))model=null;
const temporary=temporaryChatPage(location.pathname,location.search);
return {url:String(location.href||''),on_chatgpt:location.hostname==='chatgpt.com'||location.hostname.endsWith('.chatgpt.com'),temporary_chat:temporary,login_required:login,editor_ready:!!composer,generation_running:!!stop,account_plan:accountPlan(),model_label:model?String(model.textContent||'').trim().slice(0,120):(composer?'当前 ChatGPT 模型':null)};
JS);
    }

    /** Detect the current account's semantic ChatGPT model controls without inferring from labels. */
    public static function modelControlStateExpression(): string
    {
        $effort = json_encode(self::EFFORT_CONTROL, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        return self::wrap(str_replace('__EFFORT__', $effort, <<<'JS'
const composer=visibleOne(COMPOSER);if(!composer)return {ok:false,code:'CHATGPT_EDITOR_MISSING'};
const form=composer.closest('form');if(!form)return {ok:false,code:'CHATGPT_EDITOR_FORM_MISSING'};
const controls=[...form.querySelectorAll(__EFFORT__)].filter(visible);
// The same semantic toggle is captioned "思考" on a Chinese ChatGPT page.
const thinkNames=new Set(['Think','思考']);
const think=[...form.querySelectorAll('button[aria-pressed]')].filter(el=>visible(el)&&thinkNames.has(String(el.getAttribute('aria-label')||el.innerText||el.textContent||'').trim()));
let thinkPressed=null;
if(think.length===1){const pressed=think[0].getAttribute('aria-pressed');thinkPressed=pressed==='true'?true:pressed==='false'?false:null;}
const expanded=controls.length===1?controls[0].getAttribute('aria-expanded'):null;
return {ok:true,account_plan:accountPlan(),sol_available:controls.length===1,effort_control_count:controls.length,effort_menu_expanded:expanded==='true'?true:expanded==='false'?false:null,think_control_count:think.length,think_pressed:thinkPressed,document_ready:document.readyState==='complete'};
JS));
    }

    /** Focus the single visible Sol effort control and verify its current semantic node after a renderer remount. */
    public static function focusEffortControlExpression(): string
    {
        $effort = json_encode(self::EFFORT_CONTROL, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        return self::wrap(str_replace('__EFFORT__', $effort, <<<'JS'
const composer=visibleOne(COMPOSER);const form=composer?.closest('form');if(!form)return {ok:false,code:'CHATGPT_EDITOR_FORM_MISSING'};
const controls=[...form.querySelectorAll(__EFFORT__)].filter(visible);if(controls.length!==1)return {ok:false,code:'CHATGPT_MODEL_CONTROL_INVALID',count:controls.length};
const original=controls[0];original.focus();
// ChatGPT can synchronously replace the controlled button from its focus handler.
// Verify the exact semantic control in the current composer instead of retaining
// object identity with a detached pre-focus node. A lost/ambiguous focus still fails.
const currentComposer=visibleOne(COMPOSER),currentForm=currentComposer?.closest('form');
const currentControls=currentForm?[...currentForm.querySelectorAll(__EFFORT__)].filter(visible):[];
const current=currentControls.length===1?currentControls[0]:null;
return {ok:current!==null&&document.activeElement===current,expanded:current?.getAttribute('aria-expanded')==='true',remounted:current!==null&&current!==original};
JS));
    }

    /**
     * Inspect the first picker and its composer before reading model capabilities.
     * @param bool $moveFocus Whether to request focus when the model control is interactive and the picker is closed.
     * @param array{url:string,document_id:string}|null $expectedDocument Pin both identities during delayed preparation.
     * @return string CDP expression returning the control's focus, picker state, and any blocker.
     * @throws \JsonException If the shared DOM selectors cannot be encoded.
     */
    public static function initialEffortControlExpression(bool $moveFocus, ?array $expectedDocument = null): string
    {
        $picker = json_encode(self::EFFORT_MENU, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        return self::wrap(strtr(<<<'JS'
const documentFacts={url:String(location.href),document_id:Number.isFinite(performance.timeOrigin)?String(performance.timeOrigin):''};
const running=!!generationStop()||generationStopConfirmation().present;
const inspectControl=()=>{
    const composers=[...document.querySelectorAll(COMPOSER)].filter(visible);
    const composer=composers.length===1?composers[0]:null;
    const form=composer?.closest('form');
    const controls=form?[...form.querySelectorAll(MODEL_CONTROL)].filter(visible):[];
    const control=controls.length===1?controls[0]:null;
    const modalCount=[...document.querySelectorAll('[role="dialog"][aria-modal="true"],[role="alertdialog"][aria-modal="true"],dialog:modal')]
        .filter(node=>modelRendered(node)&&!node.closest(USER+','+ASSISTANT+',pre,code')).length;
    const expanded=control?.getAttribute('aria-expanded')==='true';
    const disabled=!!control&&(control.matches(':disabled')||control.getAttribute('aria-disabled')==='true');
    const interactable=!disabled&&modalCount===0&&modelRendered(control);
    const pickerId=control?.getAttribute('aria-controls');
    const picker=expanded?(pickerId?document.getElementById(pickerId):modelPickerMenu()):null;
    const pickerOpen=modalCount===0&&modelRendered(picker)&&picker.matches(__PICKER__);
    const ok=interactable&&document.activeElement===control;
    const code=ok||pickerOpen?null:modalCount>0?'CHATGPT_MODEL_DIALOG_BLOCKING'
        :composers.length>1?'CHATGPT_EDITOR_AMBIGUOUS'
        :!form?'CHATGPT_EDITOR_FORM_MISSING':!control?'CHATGPT_MODEL_CONTROL_INVALID'
        :disabled?'CHATGPT_MODEL_CONTROL_DISABLED':!interactable?'CHATGPT_MODEL_CONTROL_NOT_INTERACTIVE':'CHATGPT_MODEL_FOCUS_UNCONFIRMED';
    return {control,interactable,ok,code,expanded,picker_open:pickerOpen,count:controls.length,
        modal_count:modalCount,document_focused:document.hasFocus()};
};
const before=inspectControl();
if(__MOVE_FOCUS__&&before.interactable&&!before.ok&&!before.picker_open)before.control.focus();
const after=__MOVE_FOCUS__?inspectControl():before;
// ChatGPT can replace the controlled button during focus. Verify the current node.
const {control,interactable,...facts}=after;
return {...facts,...documentFacts,interactable,generation_running:running,remounted:control!==null&&control!==before.control};
JS, ['__MOVE_FOCUS__'=>$moveFocus ? 'true' : 'false', '__PICKER__'=>$picker]), idleModelDocument: $expectedDocument);
    }

    /** Dismiss only the optional Google-app setup dialog that appears immediately after sign-in. */
    public static function dismissOptionalSetupDialogExpression(): string
    {
        return self::wrap(<<<'JS'
const dialogs=[...document.querySelectorAll('[role="dialog"][aria-modal="true"]')].filter(visible);
const setup=dialogs.filter(el=>/^(?:选择要安装的 Google 插件|Choose Google apps to install)$/i.test(
    String(el.querySelector('h1,h2,h3')?.textContent||'').replace(/\s+/g,' ').trim()));
if(setup.length===0)return {ok:true,dismissed:false};
if(setup.length!==1)return {ok:false,dismissed:false,code:'CHATGPT_SETUP_DIALOG_AMBIGUOUS'};
const close=[...setup[0].querySelectorAll('button[type="button"]')].filter(el=>visible(el)&&
    /^(?:关闭对话框|Close dialog)$/i.test(String(el.getAttribute('aria-label')||el.textContent||'').replace(/\s+/g,' ').trim()));
if(close.length!==1)return {ok:false,dismissed:false,code:'CHATGPT_SETUP_DIALOG_CLOSE_MISSING'};
close[0].click();return {ok:true,dismissed:true};
JS);
    }

    /**
     * Read model identity and availability from the owned effort picker.
     * @param array{url:string,document_id:string}|null $expectedDocument Document to confirm after delayed preparation.
     * @return string CDP expression returning the picker state.
     * @throws \JsonException If the expected document cannot be encoded.
     */
    public static function effortSliderExpression(?array $expectedDocument = null): string
    {
        $container = json_encode(self::EFFORT_SLIDER_CONTAINER, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        return self::wrap(str_replace('__CONTAINER__', $container, <<<'JS'
const containers=modelEffortContainers(__CONTAINER__);
if(containers.length!==1)return {ok:false,open:false,code:'CHATGPT_EFFORT_SLIDER_MISSING',count:containers.length};
const sliders=containers[0].querySelectorAll('[role="slider"]');if(sliders.length!==1)return {ok:false,open:true,code:'CHATGPT_EFFORT_SLIDER_INVALID'};
const slider=sliders[0];
const parse=value=>/^-?\d+$/.test(String(value??''))?Number(value):null;
const min=parse(slider.getAttribute('aria-valuemin')),max=parse(slider.getAttribute('aria-valuemax')),value=parse(slider.getAttribute('aria-valuenow'));
if(!Number.isSafeInteger(min)||!Number.isSafeInteger(max)||!Number.isSafeInteger(value)||max<min||value<min||value>max||max-min+1<1||max-min+1>5)return {ok:false,open:true,code:'CHATGPT_EFFORT_SLIDER_INVALID'};
// Simple view can hide attached family radios. Pro restrictions, however,
// must come from this picker, never an earlier user or assistant message.
const picker=containers[0].closest('[role="menu"],[data-testid="composer-intelligence-picker-content"],[role="group"]');
const family_options=[...(picker?.querySelectorAll('[role="menuitemradio"]')||[])].map(el=>{
    const label=modelFamilyLabel(el),raw=String(el.textContent||'').replace(/\s+/g,' ').trim();
    return {label:label.slice(0,120),notice:raw.startsWith(label)?raw.slice(label.length).trim().slice(0,240):'',checked:el.getAttribute('aria-checked'),disabled:el.getAttribute('aria-disabled')==='true'};
});
const owner=modelEffortSliderOwner(containers[0]);
const described=el=>String(el?.getAttribute('aria-describedby')||'').split(/\s+/).filter(Boolean).map(id=>String(document.getElementById(id)?.textContent||'').replace(/\s+/g,' ').trim().slice(0,500)).filter(Boolean);
const descriptions=[...new Set([...described(owner),...described(slider)])];
const proRows=[...(picker?.querySelectorAll('[role="menuitemradio"]')||[])].filter(el=>{
    const label=String(el.getAttribute('aria-label')||el.innerText||el.textContent||'').replace(/\s+/g,' ').trim();
    return modelRendered(el)&&/^Pro(?:$|[\s,，:：(（\[—–-])/i.test(label);
});
const pro=proRows.length===1?proRows[0]:null;
// A quota restriction can remove the fifth slider position while its Pro radio remains.
// Its presence proves identity, not entitlement or an available fifth position.
const pro_supported=max-min+1>=5||family_options.filter(option=>/^Pro(?:$|[\s,，:：(（\[—–-])/i.test(option.label)&&['true','false'].includes(option.checked)).length===1;
const quota_labels=pro?[...new Set([String(pro.innerText||pro.textContent||'').replace(/\s+/g,' ').trim().slice(0,500),...described(pro)])].filter(Boolean):[];
const ticks=[...containers[0].querySelectorAll('[data-selected]')];
const effort_locks=ticks.length===max-min+1?ticks.map(el=>el.getAttribute('data-locked')==='true'?true:el.getAttribute('data-locked')==='false'?false:null):[];
return {ok:true,open:true,owner_focused:document.activeElement===owner,generation_running:!!generationStop(),account_plan:accountPlan(),min,max,value,option_count:max-min+1,extra_high_available:max-min+1>=4,pro_available:max-min+1>=5,pro_supported,family_options,descriptions,
    value_text:String(slider.getAttribute('aria-valuetext')||'').trim().slice(0,500),selected_disabled:slider.getAttribute('aria-disabled')==='true'||owner?.getAttribute('aria-disabled')==='true',
    pro_disabled:pro?.getAttribute('aria-disabled')==='true',pro_detail:quota_labels.join(' | '),quota_labels,effort_locks};
JS), idleModelDocument: $expectedDocument);
    }
    /**
     * Select a family inside the active picker, opening its advanced view once.
     * Omitted aria-hidden means visible by default; modelRendered still checks the
     * actual element and every ancestor for hidden/inert/transition state.
     * @param string $family Exact gateway family identity, independent of effort.
     * @param bool $expandView Permit one reversible view toggle; subsequent polls only read it.
     * @return string CDP expression reporting selection or pending view hydration for readback.
     */
    public static function selectFamilyExpression(string $family, bool $expandView = true): string
    {
        $expected = json_encode($family, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        return self::wrap(str_replace(['__FAMILY__', '__EXPAND_VIEW__'], [$expected, $expandView ? 'true' : 'false'], <<<'JS'
const family=__FAMILY__;
const picker=modelPickerMenu();if(!picker)return {ok:false,code:'CHATGPT_MODEL_MENU_MISSING',count:0};
const radios=[...picker.querySelectorAll('[role="menuitemradio"]')].filter(el=>
    ['true','false'].includes(el.getAttribute('aria-checked'))&&el.getAttribute('aria-disabled')!=='true');
let matches=radios.filter(el=>modelFamilyKey(modelFamilyLabel(el))===family);
if(matches.length===0&&family==='latest'){
    const named=radios.filter(el=>modelFamilyKey(modelFamilyLabel(el))!==null);
    if(named.length>0&&modelFamilyKey(modelFamilyLabel(named[0]))!=='gpt-5.6-sol'){
        const primary=modelFamilyKey(modelFamilyLabel(named[0]));
        matches=named.filter(el=>modelFamilyKey(modelFamilyLabel(el))===primary);
    }
}
if(matches.length!==1)return {ok:false,code:'CHATGPT_MODEL_FAMILY_OPTIONS_INVALID',count:matches.length};
if(matches[0].getAttribute('aria-checked')==='true')return {ok:true,already_selected:true};
if(!modelRendered(matches[0])){
    const views=[...picker.querySelectorAll('[data-model-picker-view]')];
    const view=views.length===1?views[0].getAttribute('data-model-picker-view'):null;
    const triggers=views.length===1&&view==='simple'
        ?[...views[0].querySelectorAll('[data-model-picker-view-toggle="true"]:not([aria-hidden="true"])')].filter(modelRendered)
        :views.length===0?[...picker.querySelectorAll('[role="menuitem"][aria-expanded="false"]:not([aria-hidden="true"])')].filter(modelRendered):[];
    if(triggers.length===1&&__EXPAND_VIEW__){triggers[0].click();return {ok:false,pending:true,view_expanded:true,code:'CHATGPT_MODEL_FAMILY_VIEW_EXPANDING',count:1};}
    return {ok:false,pending:true,code:'CHATGPT_MODEL_FAMILY_VIEW_PENDING',count:1};
}
matches[0].click();return {ok:true,already_selected:false};
JS));
    }

    /** Focus the menu item that owns the effort slider so ArrowLeft/ArrowRight change exactly one step. */
    public static function focusEffortSliderOwnerExpression(): string
    {
        $container = json_encode(self::EFFORT_SLIDER_CONTAINER, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        return self::wrap(str_replace('__CONTAINER__', $container, <<<'JS'
const containers=modelEffortContainers(__CONTAINER__);if(containers.length!==1)return {ok:false,code:'CHATGPT_EFFORT_SLIDER_MISSING'};
const owner=modelEffortSliderOwner(containers[0]);
if(!(owner instanceof HTMLElement))return {ok:false,code:'CHATGPT_EFFORT_OWNER_MISSING'};
if(!owner.hasAttribute('tabindex'))owner.setAttribute('tabindex','-1');owner.focus();return {ok:document.activeElement===owner,code:document.activeElement===owner?null:'CHATGPT_EFFORT_FOCUS_FAILED'};
JS));
    }

    /** Read Luna Think semantic state. Absence means ordinary Luna when no Sol selector exists. */
    public static function thinkStateExpression(): string
    {
        return self::wrap(<<<'JS'
const composer=visibleOne(COMPOSER);const form=composer?.closest('form');if(!form)return {ok:false,code:'CHATGPT_EDITOR_FORM_MISSING'};
const thinkNames=new Set(['Think','思考']);
const controls=[...form.querySelectorAll('button[aria-pressed]')].filter(el=>visible(el)&&thinkNames.has(String(el.getAttribute('aria-label')||el.innerText||el.textContent||'').trim()));
if(controls.length>1)return {ok:false,code:'CHATGPT_THINK_CONTROL_INVALID',count:controls.length};
if(controls.length===0)return {ok:true,count:0,pressed:false};
const pressed=controls[0].getAttribute('aria-pressed');if(pressed!=='true'&&pressed!=='false')return {ok:false,code:'CHATGPT_THINK_STATE_INVALID',count:1};
return {ok:true,count:1,pressed:pressed==='true',disabled:controls[0].disabled||controls[0].getAttribute('aria-disabled')==='true'};
JS);
    }

    /** Focus the exact semantic Think toggle before a native keyboard activation. */
    public static function focusThinkControlExpression(): string
    {
        return self::wrap(<<<'JS'
const composer=visibleOne(COMPOSER);const form=composer?.closest('form');if(!form)return {ok:false,code:'CHATGPT_EDITOR_FORM_MISSING'};
const thinkNames=new Set(['Think','思考']);
const controls=[...form.querySelectorAll('button[aria-pressed]')].filter(el=>visible(el)&&thinkNames.has(String(el.getAttribute('aria-label')||el.innerText||el.textContent||'').trim()));
if(controls.length!==1)return {ok:false,code:'CHATGPT_THINK_CONTROL_INVALID',count:controls.length};
const pressed=controls[0].getAttribute('aria-pressed');if(pressed!=='true'&&pressed!=='false')return {ok:false,code:'CHATGPT_THINK_STATE_INVALID'};
if(controls[0].disabled||controls[0].getAttribute('aria-disabled')==='true')return {ok:false,code:'CHATGPT_THINK_CONTROL_DISABLED'};
controls[0].focus();return {ok:document.activeElement===controls[0],pressed:pressed==='true'};
JS);
    }

    /** Inspect the slash-command popup used by ChatGPT to toggle Luna Think. */
    public static function thinkCommandMenuExpression(): string
    {
        return self::wrap(<<<'JS'
const popups=[...document.querySelectorAll('.popover[aria-busy="false"]')].filter(visible);
const rows=popups.length===1?[...popups[0].querySelectorAll('.__menu-item[tabindex="0"]')].filter(visible):[];
return {ok:popups.length===1&&rows.length===1,popup_count:popups.length,row_count:rows.length,highlighted:rows.length===1&&rows[0].hasAttribute('data-highlighted')};
JS);
    }

    /** Find an exact stage ACK; mismatch diagnostics describe the latest row even while it is empty. */
    public static function acknowledgementExpression(string $ack): string
    {
        $expected = json_encode(trim($ack), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        return self::wrap(str_replace('__ACK__', $expected, <<<'JS'
const expected=__ACK__;const rows=assistantTurns();
const texts=rows.map(el=>{const root=el.querySelector('.markdown,[data-markdown-text-style]')||el.querySelector('[data-message-author-role="assistant"]')||el;return String(root.innerText||root.textContent||'').replace(/\u00a0/g,' ').trim()});
const matches=texts.filter(text=>text===expected);const nonempty=texts.filter(text=>text!=='');const last=texts.at(-1)||'';const pieces=expected.split(' ');
const rawRows=rows.map(el=>{const root=el.querySelector('.markdown,[data-markdown-text-style]')||el.querySelector('[data-message-author-role="assistant"]')||el;return String(root.innerText||root.textContent||'')});
const messageTooLarge=/^(?:你提交的消息过长，请编辑后重新发送[。.!]?|The message you submitted was too long[.,]? Please (?:edit|reload the conversation and submit) (?:it|something shorter)(?: and (?:try again|resubmit))?[.!]?)(?:\s*(?:重试|Retry|Try again))?$/i.test(last);
return {ok:true,matched:matches.length===1,count:matches.length,assistant_count:rows.length,nonempty_count:nonempty.length,last_chars:last.length,last_raw:rawRows.at(-1)||'',
failure_code:messageTooLarge?'CHATGPT_MESSAGE_TOO_LARGE':null,
last_has_prefix:last.includes(pieces[0]||'__missing__'),last_has_transaction:last.includes(pieces[1]||'__missing__'),last_has_part:last.includes(pieces[2]||'__missing__'),last_has_hash:last.includes(pieces[3]||'__missing__'),
generation_running:!!generationStop()};
JS));
    }

    public static function baselineExpression(): string
    {
        return self::wrap(<<<'JS'
const composer=visibleOne(COMPOSER);
const ids=(rows,role)=>rows.map((el,i)=>turnId(el,i,role));
return {url:String(location.href||''),temporary_chat:temporaryChatPage(location.pathname,location.search),editor_ready:!!composer,generation_running:!!generationStop(),composer_text:composer?composerText(composer):'',user_ids:ids(userTurns(),'user'),assistant_ids:ids(assistantTurns(),'assistant')};
JS);
    }

    /**
     * Stop/read a checkpoint generator after its durable receipt, including a native confirmation.
     * @param bool $click Whether to initiate Stop; confirmation may complete an already initiated stop.
     * @param array $expected Exact observed URL/user/assistant identities, fenced by the caller.
     * @return string CDP action; running stays true while a dialog awaits acknowledgement.
     */
    public static function stopGenerationExpression(bool $click = true, array $expected = []): string
    {
        $data = json_encode($expected + ['click' => $click], JSON_THROW_ON_ERROR);
        return self::wrap('const expectedStop=' . $data . ";\n" . <<<'JS'
const users=userTurns(),answers=assistantTurns();
if((expectedStop.url&&String(location.href)!==expectedStop.url)
    ||(expectedStop.user_id&&(!users.length||turnId(users.at(-1),users.length-1,'user')!==expectedStop.user_id))
    ||(expectedStop.response_id&&(!answers.length||turnId(answers.at(-1),answers.length-1,'assistant')!==expectedStop.response_id)))
    return {running:true,stopped:false,owned:false};
return {owned:true,...actOnGenerationStop(expectedStop.click,true,JSON.stringify([expectedStop.url,expectedStop.user_id,expectedStop.response_id]))};
JS);
    }

    /**
     * Stop a retired physical page using its immutable identity, never the new task page's pin.
     * Hashed submission witnesses avoid persisting a live tool token in retirement diagnostics.
     * A first temporary UUID requires its submitted witness; idle controls share the composer adapter.
     * @param array $snapshot Durable retired-page identity and original submission witnesses.
     * @param bool $click Permit Stop/its known confirmation; false is an uncertainty readback.
     * @param bool $accountVerified Fresh account verification on this observer's document.
     * @return string Async CDP expression; unknown ownership or dialogs never count as idle.
     */
    public static function retiredStopExpression(array $snapshot, bool $click, bool $accountVerified): string
    {
        $expected = array_intersect_key($snapshot, array_flip(['surface_id','url','chat_mode','baseline_users',
            'accepted_initial','initial_binding_marker','turn_token_hashes','transaction_hashes','checkpoint_control_hashes','empty_page']));
        $expected += ['click'=>$click, 'account_verified'=>$accountVerified];
        return self::wrap('const retiredStop=' . json_encode($expected, JSON_THROW_ON_ERROR) . ";\n" . <<<'JS'
return (async()=>{
 const e=retiredStop,composer=visibleOne(COMPOSER),rows=userTurns(),latest=rows.at(-1);
 const fail=()=>({owned:false,generation_running:true,editor_ready:false,stopped:false});
 let expected,actual;try{expected=new URL(e.url);actual=new URL(location.href);}catch(_){return fail();}
 if(actual.origin!==expected.origin)return fail();
 const regular=e.chat_mode==='regular'&&!actual.searchParams.has('temporary-chat');
 const temporary=e.chat_mode==='temporary'&&temporaryChatPage(actual.pathname,actual.search);
 const text=[latest?.innerText,latest?.textContent].map(value=>String(value||'')).join('\n');
 const candidates=[...new Set([...(text.match(/\b(?:turn|request)_[A-Za-z0-9_-]{16,}\b/g)||[]),
     ...(text.match(/\bcontrol_[a-f0-9]{64}\b/g)||[]),
     ...(text.match(/\bctx_[a-f0-9]{16,}\b/gi)||[])])];
 const hashes=new Set([...(e.turn_token_hashes||[]),...(e.transaction_hashes||[]),...(e.checkpoint_control_hashes||[])]);
 let witnessed=!!e.initial_binding_marker&&text.includes(e.initial_binding_marker);
 for(const candidate of candidates){
   const digest=await crypto.subtle.digest('SHA-256',new TextEncoder().encode(candidate));
   const hash=[...new Uint8Array(digest)].map(value=>value.toString(16).padStart(2,'0')).join('');
   if(hashes.has(hash)){witnessed=true;break;}
 }
 // Both chat modes acquire a UUID after their first send. Permit only the root-to-ID
 // transition in the same mode, with an exact submitted token/transaction witness.
 const initialMove=expected.pathname==='/'&&witnessed
     &&((regular&&/^\/c\/[0-9a-f-]{36}$/i.test(actual.pathname))
         ||(temporary&&temporaryChatPage(expected.pathname,expected.search)&&actual.pathname!=='/'));
 const sameSaved=regular&&/^\/c\/[0-9a-f-]{36}\/?$/i.test(expected.pathname)
     &&actual.pathname.replace(/\/$/,'').toLowerCase()===expected.pathname.replace(/\/$/,'').toLowerCase();
 if(actual.href!==expected.href&&!initialMove&&!sameSaved)return fail();
 const saved=regular&&/^\/c\/[0-9a-f-]{36}$/i.test(actual.pathname)&&e.account_verified;
 const ids=rows.map((row,index)=>turnId(row,index,'user'));
 const users=e.baseline_users||[],fresh=ids.filter(id=>!users.includes(id));
 const initial=e.accepted_initial&&users.length===0&&ids.length===1;
 const baseline=users.length>0&&ids.some(id=>users.includes(id));
 if((initial||baseline)&&fresh.length===1&&fresh[0]===ids.at(-1)
     &&/^group:user:[0-9a-f-]{36}$/i.test(fresh[0]))witnessed=true;
 const empty=e.empty_page&&rows.length===0&&assistantTurns().length===0;
 if((!regular&&!temporary)||(!saved&&!witnessed&&!empty))return fail();
 // Hashing yields to the page. A same-document navigation or composer/message remount
 // must invalidate the witness before Stop queries the current DOM, not after its click.
 const currentLatest=userTurns().at(-1);
 if(location.href!==actual.href||visibleOne(COMPOSER)!==composer
     ||currentLatest!==latest||(latest&&!latest.isConnected)||(composer&&!composer.isConnected)
     ||[currentLatest?.innerText,currentLatest?.textContent].map(value=>String(value||'')).join('\n')!==text)return fail();
 const action=actOnGenerationStop(e.click,e.click,'retired:'+e.surface_id);
 const form=composer?.closest('form');
 const buttons=form?[...form.querySelectorAll('button')].filter(visible):[];
 const sends=composer?composerSendButtons(composer):[];
 const voices=buttons.filter(button=>/^(?:composer-speech-button|voice-mode-button)$/.test(button.getAttribute('data-testid')||'')
     ||/^(?:开始语音|開始語音|Start voice(?: mode)?|Use voice mode)$/i.test(button.getAttribute('aria-label')||''));
 // A primary square with an unrecognized localized label is not an idle witness.
 // Require an explicit Send/voice identity; unknown controls keep the task parked.
 const idleControl=sends.length===1||voices.length===1;
 // Require a usable composer in addition to no Stop. An error/loading screen without
 // controls cannot certify that a remote generation ended.
 const ready=idleControl&&!!composer&&!composer.disabled&&!composer.readOnly
     &&composer.getAttribute('aria-disabled')!=='true'&&composer.getAttribute('contenteditable')!=='false';
 return {owned:true,generation_running:!!action.running,editor_ready:ready,...action};
})()
JS);
    }

    /**
     * Stop/read only a manually interrupted task's verified document and user-message witness.
     * @param string $url Persisted target URL. @param array $tokens Current task/part transport identities, never logged.
     * @param array $users Exact pre-send user identities, also fencing truncated long-message witnesses.
     * @param bool $click False reads acknowledgement; true may click the unique semantic Stop control.
     * @param bool $requireWitness Require the exact task message even when the composer is idle.
     * @param bool $acceptedInitialUser Durable proof that the current document accepted its first user submission.
     * @param bool $verifiedSavedChat Caller verified the exact saved chat, account, document and current owner; user bubbles may be virtualized.
     * @param bool $confirm Allow the known native stop confirmation during this owned stop operation; false is read-only when click is false.
     * @param string $initialBindingMarker Exact physical response ID whose binding header was durably submitted in this ordinary document.
     * @param string $temporarySubmission Exact accepted physical response ID for the fenced temporary document.
     * @return string CDP expression returning ownership, composer readiness and generation state.
     */
    public static function userStopExpression(string $url, array $tokens, array $users, bool $click,
        bool $requireWitness = false, bool $acceptedInitialUser = false, string $chatMode = 'temporary',
        bool $verifiedSavedChat = false, bool $confirm = false, string $initialBindingMarker = '',
        string $temporarySubmission = '', bool $allowLaterWebTurns = false): string
    {
        $expected = json_encode(['url' => $url, 'tokens' => array_values($tokens), 'users' => array_values($users),
            'click' => $click, 'requireWitness' => $requireWitness,
            'acceptedInitialUser' => $acceptedInitialUser, 'chatMode' => $chatMode,
            'verifiedSavedChat' => $verifiedSavedChat, 'confirm' => $confirm,
            'initialBindingMarker' => $initialBindingMarker, 'temporarySubmission' => $temporarySubmission,
            'allowLaterWebTurns' => $allowLaterWebTurns], JSON_THROW_ON_ERROR);
        return self::wrap('const expected=' . $expected . ";\n" . <<<'JS'
const composer=visibleOne(COMPOSER),rows=userTurns();
const latest=rows.at(-1),identity=latest?turnId(latest,rows.length-1,'user'):null;
// A long user bubble may hide its tail when collapsed. Its exact transport witness
// can remain in textContent even though innerText omits it; never search older turns.
const tokenWitness=expected.tokens.some(token=>[latest?.innerText,latest?.textContent].some(text=>String(text||'').includes(token)));
// The ordinary-chat binding header is at the front of the accepted physical message.
// Its exact identity survives collapsed tails and provisional native group IDs.
// Native groups contain both roles; an assistant quoting the header is not a witness.
const bindingUser=latest?.querySelector('[data-user-message-bubble]')||latest;
const initialBindingWitness=expected.chatMode==='regular'&&!!expected.initialBindingMarker
    &&[bindingUser?.innerText,bindingUser?.textContent].some(text=>String(text||'').includes(
        '<rcmaker_chat_binding>'+expected.initialBindingMarker+'</rcmaker_chat_binding>'));
// Initial ordinary replies can render Activity without any user bubble. Reuse only
// the native answer already observed for this accepted first submission, in this
// same document. A new page, another response or another saved URL has no witness.
const initialResponseWitness=expected.chatMode==='regular'&&expected.acceptedInitialUser
    &&expected.users.length===0&&rows.length===0&&observedInitialResponse(expected.initialBindingMarker);
// A Temporary Chat can unmount its user bubble during a tool-running answer. The
// earlier native group on this very document can still identify the active reply.
const temporaryAnchor=globalThis[Symbol.for('rcmaker.temporary.response')];
const temporaryResponseWitness=expected.chatMode==='temporary'&&!!expected.temporarySubmission
    &&rows.length===0&&temporaryAnchor?.source===expected.temporarySubmission
    &&temporaryAnchor.url===expected.url&&temporaryAnchor.url===String(location.href||'')
    &&(()=>{
        const ids=assistantTurns().map((el,index)=>turnId(el,index,'assistant'));
        return ids.at(-1)===temporaryAnchor.assistant&&ids.filter(id=>id===temporaryAnchor.assistant).length===1;
    })();
// ChatGPT truncates long user bubbles in the DOM, not merely their visible layout.
// On the exact retained URL, one fresh native group after still-present baseline
// groups proves the submitted user turn without requiring its hidden token tail.
// A proven first submission has an intentionally empty baseline. It must still be
// the document's only user group, with a native ID, on the exact retained URL.
// Never infer that first-send proof from an empty baseline alone.
const ids=rows.map((el,index)=>turnId(el,index,'user'));
const fresh=ids.filter(id=>!expected.users.includes(id));
const baselineWitness=expected.users.length>0&&ids.some(id=>expected.users.includes(id));
const initialWitness=expected.acceptedInitialUser&&expected.users.length===0&&ids.length===1;
const retainedIdentityWitness=String(location.href||'')===expected.url&&(baselineWitness||initialWitness)
    &&fresh.length===1&&fresh[0]===identity
    &&/^group:user:[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/i.test(identity||'');
let witness=tokenWitness||initialBindingWitness||initialResponseWitness||temporaryResponseWitness||retainedIdentityWitness||(!expected.tokens.length&&!!identity&&!expected.users.includes(identity));
const evidence={url:String(location.href||''),initial_binding_witness:initialBindingWitness,token_witness:tokenWitness,
    initial_response_witness:initialResponseWitness,retained_identity_witness:retainedIdentityWitness,user_count:rows.length};
let sameOrigin=false;try{sameOrigin=new URL(location.href).origin===new URL(expected.url).origin;}catch(_){}
// A just-submitted root page may acquire its saved UUID during the stop read.
// Only its exact message or previously observed native reply authorizes this
// first transition, never UUID A -> B.
const initialNavigation=(initialBindingWitness||initialResponseWitness)&&sameOrigin&&new URL(expected.url).pathname==='/'
    &&/^(?:\/c\/)[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/i.test(location.pathname);
const regular=sameOrigin&&expected.chatMode==='regular'&&!new URLSearchParams(location.search).has('temporary-chat')
    &&(String(location.href||'')===expected.url||initialNavigation)
    &&/^\/(?:c\/[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12})?$/i.test(location.pathname);
const temporary=sameOrigin&&(expected.chatMode==='temporary'?temporaryChatPage(location.pathname,location.search):regular);
if(!temporary)return {...evidence,owned:false,page_invalid:true,generation_running:false,editor_ready:!!composer,stopped:false};
// A persisted ordinary conversation can contain several accepted incremental/continuation
// messages after its first physical response. Its freshly verified account/UUID ownership
// is authoritative; the original token need not be repeated in its latest user bubble.
if(regular&&String(location.href||'')===expected.url&&expected.verifiedSavedChat)witness=true;
const owned=String(location.href||'')===expected.url||witness;
const stops=[...new Set([
    ...document.querySelectorAll('[data-testid="stop-button"]'),
    ...[...(composer?.closest('form')?.querySelectorAll('button[aria-label]')||[])]
        .filter(button=>/^(?:Stop|Stop generating|停止|停止生成)$/.test(String(button.getAttribute('aria-label')||'').trim()))
])].filter(visible);
evidence.stop_count=stops.length;
if(stops.length>1)return {...evidence,owned:false,generation_running:true,editor_ready:!!composer,stopped:false};
const stop=generationStop(),confirmation=generationStopConfirmation();
// An earlier exact submission identifies the retained page when a user has continued
// it directly. It does not authorize stopping that newer answer.
const sourceToken=expected.tokens[0];
const laterWebTurn=expected.allowLaterWebTurns&&!!sourceToken&&!tokenWitness&&!initialBindingWitness
    &&String(location.href||'')===expected.url&&(expected.chatMode==='temporary'||expected.verifiedSavedChat)
    &&rows.slice(0,-1).some((row,index)=>!expected.users.includes(ids[index])
        &&String(row?.textContent||'').includes(sourceToken));
if(laterWebTurn)return {...evidence,owned:true,later_web_turn:true,generation_running:!!stop||confirmation.present,
    editor_ready:!!composer&&!confirmation.present,stopped:false};
// An idle owned composer acknowledges a stop; a running answer also needs its task message witness.
if(!owned||((stop||confirmation.present||expected.requireWitness)&&!witness))
    return {...evidence,owned:false,generation_running:!!stop||confirmation.present,editor_ready:!!composer,stopped:false};
const action=actOnGenerationStop(expected.click,expected.confirm,JSON.stringify([expected.url,expected.tokens,identity]));
return {...evidence,owned:true,generation_running:action.running,editor_ready:!!composer&&!action.confirmation_pending,
    stopped:action.stopped,confirmation_pending:action.confirmation_pending,confirmation_clicked:action.confirmation_clicked};
JS);
    }

    /** Read the visible Temporary Chat personalization state without mutating it. */
    public static function personalizationStateExpression(): string
    {
        return self::wrap(<<<'JS'
const label=el=>String(el.getAttribute?.('aria-label')||el.innerText||el.textContent||'').replace(/\s+/g,' ').trim();
const buttons=[...document.querySelectorAll('button')].filter(visible);
const personalized=buttons.filter(el=>/^(Personalized|个性化)$/i.test(label(el)));
const unpersonalized=buttons.filter(el=>/^(Unpersonalized|非个性化)$/i.test(label(el)));
const controls=[...document.querySelectorAll('[data-testid="thread-header-right-actions"] [aria-haspopup="menu"],#conversation-header-actions [aria-haspopup="menu"],[data-content-sheet-root] > button[aria-expanded][aria-controls]')].filter(visible);
let state='missing';
if(personalized.length===1&&unpersonalized.length===0)state='personalized';
else if(personalized.length===0&&unpersonalized.length===1)state='unpersonalized';
else if(personalized.length!==0||unpersonalized.length!==0)state='invalid';
return {state,personalized_count:personalized.length,unpersonalized_count:unpersonalized.length,structural_count:controls.length};
JS);
    }

    /** Open the labeled or structural personalization menu used by Temporary Chat. */
    public static function personalizationOpenExpression(bool $structuralOnly = false): string
    {
        $structural = $structuralOnly ? 'true' : 'false';
        return self::wrap(str_replace('__STRUCTURAL__', $structural, <<<'JS'
const label=el=>String(el.getAttribute?.('aria-label')||el.innerText||el.textContent||'').replace(/\s+/g,' ').trim();
const buttons=[...document.querySelectorAll('button')].filter(visible);
const unpersonalized=buttons.filter(el=>/^(Unpersonalized|非个性化)$/i.test(label(el)));
const controls=[...document.querySelectorAll('[data-testid="thread-header-right-actions"] [aria-haspopup="menu"],#conversation-header-actions [aria-haspopup="menu"],[data-content-sheet-root] > button[aria-expanded][aria-controls]')].filter(visible);
let control=null,mode='';
if(!__STRUCTURAL__&&unpersonalized.length===1){control=unpersonalized[0];mode='labeled';}
else if(controls.length===1){control=controls[0];mode='structural';}
if(!control)return {ok:false,code:'CHATGPT_PERSONALIZATION_CONTROL_MISSING',unpersonalized_count:unpersonalized.length,structural_count:controls.length};
control.click();
return {ok:true,mode,menu_id:String(control.getAttribute('aria-controls')||'')};
JS));
    }

    /** Read the currently opened personalization menu and its exact two checked choices. */
    public static function personalizationMenuExpression(): string
    {
        return self::wrap(<<<'JS'
const controls=[...document.querySelectorAll('[data-testid="thread-header-right-actions"] [aria-haspopup="menu"],#conversation-header-actions [aria-haspopup="menu"],[data-content-sheet-root] > button[aria-expanded][aria-controls]')].filter(visible);
const menus=[];
for(const control of controls){const id=String(control.getAttribute('aria-controls')||'');if(!id)continue;const menu=document.getElementById(id);if(menu&&visible(menu))menus.push(menu);}
if(menus.length!==1)return {open:false,menu_count:menus.length,choice_count:0,checked_index:-1,labels:[]};
const choices=[...menus[0].querySelectorAll('[role="menuitemradio"],[role="radio"]')].filter(visible);
const labels=choices.map(el=>String(el.innerText||el.textContent||'').replace(/\s+/g,' ').trim());
const checked=choices.map(el=>el.getAttribute('aria-checked')==='true'||el.getAttribute('data-state')==='checked');
const checkedIndexes=checked.map((value,index)=>value?index:-1).filter(index=>index>=0);
return {open:true,menu_count:1,choice_count:choices.length,checked_index:checkedIndexes.length===1?checkedIndexes[0]:-1,labels};
JS);
    }

    /** Select Personalized by label, or a specific structural choice index when labels are unavailable. */
    public static function personalizationSelectExpression(?int $index = null): string
    {
        $target = $index === null ? 'null' : (string) max(0, $index);
        return self::wrap(str_replace('__INDEX__', $target, <<<'JS'
const controls=[...document.querySelectorAll('[data-testid="thread-header-right-actions"] [aria-haspopup="menu"],#conversation-header-actions [aria-haspopup="menu"],[data-content-sheet-root] > button[aria-expanded][aria-controls]')].filter(visible);
const menus=[];
for(const control of controls){const id=String(control.getAttribute('aria-controls')||'');if(!id)continue;const menu=document.getElementById(id);if(menu&&visible(menu))menus.push(menu);}
if(menus.length!==1)return {ok:false,code:'CHATGPT_PERSONALIZATION_MENU_MISSING'};
const choices=[...menus[0].querySelectorAll('[role="menuitemradio"],[role="radio"]')].filter(visible);
if(choices.length!==2)return {ok:false,code:'CHATGPT_PERSONALIZATION_CHOICES_INVALID',count:choices.length};
const requested=__INDEX__;
let choice=null;
if(requested===null){const exact=choices.filter(el=>/^(Personalized|个性化)$/i.test(String(el.innerText||el.textContent||'').replace(/\s+/g,' ').trim()));if(exact.length!==1)return {ok:false,code:'CHATGPT_PERSONALIZATION_PERSONALIZED_MISSING',count:exact.length};choice=exact[0];}
else if(Number.isInteger(requested)&&requested>=0&&requested<choices.length)choice=choices[requested];
if(!choice)return {ok:false,code:'CHATGPT_PERSONALIZATION_CHOICE_INVALID'};
choice.click();return {ok:true};
JS));
    }

    public static function focusAndClearExpression(): string
    {
        return self::wrap(<<<'JS'
const composer=visibleOne(COMPOSER);
if(!composer)return {ok:false,code:'CHATGPT_EDITOR_MISSING'};
composer.focus();
if(composer instanceof HTMLTextAreaElement||composer instanceof HTMLInputElement){composer.value='';composer.dispatchEvent(new Event('input',{bubbles:true}));}
else{const selection=getSelection();const range=document.createRange();range.selectNodeContents(composer);selection?.removeAllRanges();selection?.addRange(range);document.execCommand('delete',false);selection?.removeAllRanges();composer.dispatchEvent(new InputEvent('input',{bubbles:true,inputType:'deleteContentBackward',data:null}));}
const text=composerText(composer);
const connectorCount=composer.querySelectorAll('[data-id^="plugin:"],[app-mention-path^="app://"],[data-prompt-link-href^="app://"]').length;
return {ok:text===''&&connectorCount===0,text,connector_count:connectorCount};
JS);
    }

    /** Focus the active composer without changing its mention, connector pill, or prompt text. */
    public static function focusComposerExpression(): string
    {
        return self::wrap(<<<'JS'
const composer=visibleOne(COMPOSER);if(!composer)return {ok:false,code:'CHATGPT_EDITOR_MISSING'};
composer.focus();
return {ok:document.activeElement===composer,code:document.activeElement===composer?null:'CHATGPT_EDITOR_FOCUS_FAILED'};
JS);
    }

    public static function composerTextExpression(): string
    {
        return self::wrap(<<<'JS'
const composer=visibleOne(COMPOSER);return {ok:!!composer,text:composer?composerText(composer):''};
JS);
    }

    /**
     * Read the unique idle composer before native draft cleanup in a saved chat.
     * @param bool $focus Focus that composer without editing its controlled state.
     * @param array $expected Optional exact URL and latest staged ACK, checked before any focus.
     * @return string CDP expression returning draft/selection facts and bounded failure diagnostics,
     *     never conversation text or exception messages. Exceptions remain a failed observation.
     */
    public static function connectorComposerStateExpression(bool $focus = false, array $expected = []): string
    {
        $expression = self::wrap(str_replace(['__FOCUS__', '__EXPECTED__'], [$focus ? 'true' : 'false',
            json_encode($expected, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)], <<<'JS'
const expected=__EXPECTED__;
if(expected.url&&String(location.href)!==expected.url)return {ok:false,code:'CHATGPT_CHAT_IDENTITY_CHANGED'};
if(expected.stage_ack){
    const texts=assistantTurns().map(el=>{const root=el.querySelector('.markdown,[data-markdown-text-style]')||el.querySelector('[data-message-author-role="assistant"]')||el;return String(root.innerText||root.textContent||'').replace(/\u00a0/g,' ').trim()});
    if(texts.at(-1)!==expected.stage_ack||texts.filter(text=>text===expected.stage_ack).length!==1)
        return {ok:false,code:'CHATGPT_CHAT_IDENTITY_CHANGED'};
}
const composers=[...document.querySelectorAll(COMPOSER)].filter(visible);
if(composers.length!==1)return {ok:false,code:'CHATGPT_EDITOR_MISSING',composer_count:composers.length};
const composer=composers[0];
const facts={composer_count:1,generation_running:!!generationStop(),disabled:!!composer.disabled,
    read_only:!!composer.readOnly,aria_disabled:composer.getAttribute('aria-disabled')==='true',
    editable:'value' in composer||composer.isContentEditable};
if((facts.generation_running&&!expected.live_steering)||facts.disabled||facts.read_only||facts.aria_disabled||!facts.editable
    ||(expected.live_steering&&generationStopConfirmation().present))
    return {ok:false,code:'CHATGPT_EDITOR_NOT_READY',...facts};
if(__FOCUS__)composer.focus();
const selection=getSelection(),inside='value' in composer
    ?document.activeElement===composer
    :!!selection&&composer.contains(selection.anchorNode)&&composer.contains(selection.focusNode);
return {ok:true,...facts,url:String(location.href),focused:document.activeElement===composer,selection_inside:inside,
    text:composerText(composer),
    connector_count:composer.querySelectorAll('[data-id^="plugin:"],[app-mention-path^="app://"],[data-prompt-link-href^="app://"]').length};
JS));
        // Runtime.evaluate reports script exceptions separately from transport errors. Keep this
        // reader's existing failure behavior while retaining a safe reason instead of losing it.
        return '(function(){try{return ' . $expression . ';}catch(error){return {ok:false,'
            . 'code:"CHATGPT_EDITOR_OBSERVATION_FAILED",exception_name:'
            . '["Error","TypeError","ReferenceError","RangeError","SyntaxError","DOMException",'
            . '"SecurityError","InvalidStateError","NotSupportedError","AbortError"].includes(error?.name)'
            . '?error.name:"Error"};}})()';
    }

    /**
     * Insert a complete prompt atomically into the focused ChatGPT composer.
     *
     * CDP Input.insertText is treated as live typing by ChatGPT's Lexical editor. Markdown-like
     * transport text can therefore be rewritten into rich nodes before our integrity readback.
     * Connector selection replaces ChatGPT's Lexical composer subtree, so every call reacquires the
     * currently visible composer and deliberately places the caret at its document end. This keeps
     * the selected Connector pill intact and appends the prompt after it instead of trusting the
     * selection/focus left behind by the pre-selection editor.
     */
    public static function insertPlainTextExpression(string $text): string
    {
        $value = json_encode($text, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        return self::wrap(str_replace('__VALUE__', $value, <<<'JS'
const composer=visibleOne(COMPOSER);if(!composer)return {ok:false,code:'CHATGPT_EDITOR_MISSING'};
if(document.activeElement!==composer)composer.focus();
if(document.activeElement!==composer)return {ok:false,code:'CHATGPT_EDITOR_FOCUS_FAILED'};
const selection=getSelection();if(!selection)return {ok:false,code:'CHATGPT_EDITOR_SELECTION_MISSING'};
const range=document.createRange();range.selectNodeContents(composer);range.collapse(false);selection.removeAllRanges();selection.addRange(range);
if(!selection.isCollapsed||!selection.anchorNode||!composer.contains(selection.anchorNode))return {ok:false,code:'CHATGPT_EDITOR_CARET_FAILED'};
const ok=document.execCommand('insertText',false,__VALUE__);
return {ok:!!ok,code:ok?null:'CHATGPT_EDITOR_INSERT_REJECTED'};
JS));
    }

    /** Exact connector pill currently attached to the active composer. */
    public static function connectorSelectedExpression(string $connectorName): string
    {
        $name = json_encode($connectorName, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        return self::wrap(strtr(<<<'JS'
const composer=visibleOne(COMPOSER);if(!composer)return {selected:false,count:0,code:'CHATGPT_EDITOR_MISSING'};
const name=__CONNECTOR__;
__CONNECTOR_SELECTION__
return {selected,count:controls.length,total_count:pills.length,
    code:pills.length>1?'CHATGPT_CONNECTOR_CONFLICT':null};
JS, ['__CONNECTOR__'=>$name, '__CONNECTOR_SELECTION__'=>self::CONNECTOR_SELECTION_SCRIPT]));
    }

    /**
     * Read the exact Connector and body from the same rendered, writable composer.
     * @param string $connectorName Exact name pinned to the current task's tool binding.
     * @param bool $liveSteering Allow generation only during the existing inline-steering phase.
     * @return string Read-only CDP expression returning page identity, readiness and body emptiness.
     * @throws \JsonException If the connector name cannot be encoded.
     */
    public static function selectedConnectorComposerExpression(string $connectorName, bool $liveSteering = false): string
    {
        $name = json_encode($connectorName, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        return self::wrap(strtr(<<<'JS'
const url=String(location.href),composers=[...document.querySelectorAll(COMPOSER)].filter(visible);
const facts={url,composer_count:composers.length};
if(composers.length!==1)return {ok:false,...facts,code:composers.length?'CHATGPT_EDITOR_AMBIGUOUS':'CHATGPT_EDITOR_MISSING'};
const composer=composers[0],name=__CONNECTOR__;
facts.generation_running=!!generationStop();
if((facts.generation_running&&!__LIVE_STEERING__)||generationStopConfirmation().present||composer.disabled
    ||composer.readOnly||composer.getAttribute('aria-disabled')==='true'||!('value' in composer||composer.isContentEditable))
    return {ok:false,...facts,code:'CHATGPT_EDITOR_NOT_READY'};
__CONNECTOR_SELECTION__
facts.connector_count=pills.length;
if(!selected)return {ok:false,...facts,code:controls.length>1?'CHATGPT_CONNECTOR_DUPLICATE':
    pills.length>1?'CHATGPT_CONNECTOR_CONFLICT':'CHATGPT_CONNECTOR_NOT_SELECTED'};
__CONNECTOR_PROMPT__
return {ok:true,...facts,empty:text===''};
JS, ['__CONNECTOR__'=>$name, '__LIVE_STEERING__'=>$liveSteering ? 'true' : 'false',
            '__CONNECTOR_SELECTION__'=>self::CONNECTOR_SELECTION_SCRIPT, '__CONNECTOR_PROMPT__'=>self::CONNECTOR_PROMPT_SCRIPT]));
    }

    /** All selected connector identities, used to prove setup verification leaves the composer clean. */
    public static function connectorControlsExpression(): string
    {
        return self::wrap(<<<'JS'
const composer=visibleOne(COMPOSER);if(!composer)return {ok:false,keywords:[],text:''};
const keywords=[...composer.querySelectorAll('[data-id^="plugin:"][data-keyword],[app-mention-path^="app://"][app-mention-display-name][data-prompt-link-href^="app://"]')]
    .filter(el=>visible(el)&&(!el.hasAttribute('app-mention-path')||el.getAttribute('app-mention-path')===el.getAttribute('data-prompt-link-href')))
    .map(el=>String(el.getAttribute('data-keyword')||el.getAttribute('app-mention-display-name')||''));
return {ok:true,keywords,text:composerText(composer)};
JS);
    }

    /**
     * Read the mention menu for the configured Connector.
     * @param string $connectorName Full configured name.
     * @param ?string $searchUrl During a delayed steering read, require the original URL and untouched search.
     * @return string Read-only menu observation.
     */
    public static function connectorMenuExpression(string $connectorName, ?string $searchUrl = null): string
    {
        $name = json_encode($connectorName, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $searchGuard = '';
        if ($searchUrl !== null) {
            $searchGuard = 'const searchUrl=' . json_encode($searchUrl, JSON_THROW_ON_ERROR) . ";\n" . <<<'JS'
const searchEditors=[...document.querySelectorAll(COMPOSER)].filter(visible);
const searchQuery=name.startsWith('RCMAKER ')?'@RCMAKER':'@codex';
if(location.href!==searchUrl||searchEditors.length!==1||composerText(searchEditors[0]).trim()!==searchQuery)
    return {open:false,visible_count:0,exact_count:0};
JS;
            $searchGuard .= "\n";
        }
        return self::wrap(strtr(<<<'JS'
const name=__CONNECTOR__;
__SEARCH_GUARD__const rows=[...document.querySelectorAll('.__menu-item[tabindex="0"],[data-mention-list-scroll-area] button[data-list-navigation-item="true"]')].filter(visible);
const title=el=>String((el.innerText||el.textContent||'').split('\n')[0]||'').replace(/\s+/g,' ').trim();
const titles=rows.map(title);
// The current mention list can render the same Connector name twice inside one button
// (visual label plus a second accessibility label). Accept only that exact repetition.
const exactName=label=>label===name||label===name+' '+name||label===name+name;
const exact=rows.map((row,index)=>({row,index,title:title(row)})).filter(entry=>exactName(entry.title)
    ||[...entry.row.querySelectorAll('*')].some(el=>exactName(String(el.textContent||'').replace(/\s+/g,' ').trim())));
const highlighted=rows.map((row,index)=>row.hasAttribute('data-highlighted')||row.getAttribute('aria-current')==='true'?index:-1).filter(index=>index>=0);
return {open:rows.length>0,visible_count:rows.length,exact_count:exact.length,exact_index:exact.length===1?exact[0].index:-1,
exact_navigation_button:exact.length===1&&exact[0].row.matches('[data-mention-list-scroll-area] button[data-list-navigation-item="true"]'),
exact_highlighted:exact.length===1&&(exact[0].row.hasAttribute('data-highlighted')||exact[0].row.getAttribute('aria-current')==='true'),
highlighted_index:highlighted.length===1?highlighted[0]:-1,highlighted_title:highlighted.length===1?titles[highlighted[0]]:null,titles};
JS, ['__CONNECTOR__'=>$name, '__SEARCH_GUARD__'=>$searchGuard]));
    }

    /** Activate exactly one matching connector row after connectorMenuExpression proves uniqueness. */
    public static function connectorSelectExpression(string $connectorName): string
    {
        $name = json_encode($connectorName, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        return self::wrap(str_replace('__CONNECTOR__', $name, <<<'JS'
const name=__CONNECTOR__;
const rows=[...document.querySelectorAll('.__menu-item[tabindex="0"],[data-mention-list-scroll-area] button[data-list-navigation-item="true"]')].filter(visible);
const title=el=>String((el.innerText||el.textContent||'').split('\n')[0]||'').replace(/\s+/g,' ').trim();
const exactName=label=>label===name||label===name+' '+name||label===name+name;
const exact=rows.filter(row=>exactName(title(row))
    ||[...row.querySelectorAll('*')].some(el=>exactName(String(el.textContent||'').replace(/\s+/g,' ').trim())));
if(exact.length!==1)return {ok:false,code:exact.length>1?'CHATGPT_CONNECTOR_DUPLICATE':'CHATGPT_CONNECTOR_MISSING',count:exact.length};
exact[0].scrollIntoView({block:'nearest',inline:'nearest'});exact[0].click();return {ok:true};
JS));
    }

    /** Composer text with connector pills removed, used for exact prompt-integrity verification. */
    public static function promptTextExpression(): string
    {
        return self::wrap(strtr(<<<'JS'
const composer=visibleOne(COMPOSER);if(!composer)return {ok:false,text:''};
__CONNECTOR_PROMPT__
return {ok:true,text};
JS, ['__CONNECTOR_PROMPT__'=>self::CONNECTOR_PROMPT_SCRIPT]));
    }

    /** Read the native submit control; experimental steering also rejects a blocking dialog. */
    public static function sendReadinessExpression(bool $steering = false): string
    {
        return self::wrap(str_replace('__STEERING__', $steering ? 'true' : 'false', <<<'JS'
const composer=visibleOne(COMPOSER);if(!composer)return {ready:false,code:'CHATGPT_EDITOR_MISSING'};
if(__STEERING__&&[...document.querySelectorAll(COMPOSER)].filter(visible).length!==1)return {ready:false,code:'CHATGPT_EDITOR_AMBIGUOUS'};
const buttons=composerSendButtons(composer);
if(buttons.length!==1)return {ready:false,code:buttons.length?'CHATGPT_SEND_BUTTON_AMBIGUOUS':'CHATGPT_SEND_BUTTON_MISSING'};
const button=buttons[0];
if(__STEERING__&&(button===generationStop()||generationStopConfirmation().present))return {ready:false,code:'CHATGPT_SEND_NOT_READY'};
if(button.disabled||button.getAttribute('aria-disabled')==='true')return {ready:false,code:'CHATGPT_SEND_DISABLED'};
return {ready:true,code:null};
JS));
    }

    /**
     * Verify an idle, unchanged draft before extending a disabled Send wait or leaving it.
     * @param string $expected Text already inserted for this turn.
     * @param bool $withConnector Compare after removing the expected type of native pill.
     * @return string Read-only expression returning document identity and booleans, never draft text.
     */
    public static function preparedSendDraftExpression(string $expected, bool $withConnector): string
    {
        return self::wrap(strtr(<<<'JS'
const documentId=performance.timeOrigin;
const state={url:String(location.href),document_id:Number.isFinite(documentId)&&documentId>0?String(documentId):'',
    matched:false,ready:false};
const editors=[...document.querySelectorAll(COMPOSER)].filter(visible);
if(editors.length!==1||generationStop()||generationStopConfirmation().present
    ||visibleOne('[aria-modal="true"]'))return state;
const composer=editors[0];
if(composer.disabled||composer.readOnly||composer.getAttribute('aria-disabled')==='true'
    ||composer.closest('[inert]')||(!composer.isContentEditable&&!('value'in composer)))return state;
const buttons=composerSendButtons(composer);
if(buttons.length!==1)return state;
__DRAFT_TEXT__
const expected=__EXPECTED__.replace(/\u00a0/g,' ');
const button=buttons[0];
state.matched=expected.trim()!==''&&text===expected;
state.ready=state.matched&&!button.matches(':disabled')&&button.getAttribute('aria-disabled')!=='true'&&!button.closest('[inert]');
return state;
JS, ['__DRAFT_TEXT__'=>$withConnector ? self::CONNECTOR_PROMPT_SCRIPT : 'const text=composerText(composer);',
            '__EXPECTED__'=>json_encode($expected, JSON_THROW_ON_ERROR)]));
    }

    /** Follow the newest visible ChatGPT turn only through its uniquely named scroll control. */
    public static function followLatestMessageExpression(): string
    {
        return <<<'JS'
(()=>{
  const buttons=[...document.querySelectorAll('button[aria-label="滚动到底部"],button[aria-label="Scroll to bottom"]')]
    .filter(button=>{
      if(button.closest('[data-chatgpt-composer]'))return false;
      const style=getComputedStyle(button),rect=button.getBoundingClientRect();
      return style.display!=='none'&&style.visibility!=='hidden'&&Number(style.opacity||1)!==0
        &&rect.width>0&&rect.height>0&&rect.bottom>0&&rect.top<innerHeight;
    });
  if(buttons.length!==1)return {followed:false,reason:buttons.length===0?'absent':'ambiguous'};
  buttons[0].click();
  return {followed:true};
})()
JS;
    }

    /**
     * Select a compatible file input owned by the active composer and verify exact finished uploads.
     * Hidden inputs remain eligible; attachment count, accept types and form ownership must agree.
     * @param list<string> $filenames Exact attachment basenames expected in the composer.
     * @param bool $imageOnly Require decoded image previews instead of document cards.
     * @param list<string> $mimeTypes Optional validated MIME types, in filename order.
     * @param bool $ordinaryChat Enable saved-chat composer input selection.
     * @param array{key?:string,byte_sizes?:list<int>} $upload Optional document-scoped batch witness. Sizes arm a
     *     native input observer before assignment, while a key alone only reads that witness.
     * @return string DOM expression; attachment readiness requires complete, owned preview evidence.
     * @throws \JsonException If the input metadata cannot be serialized.
     */
    public static function attachmentStateExpression(array $filenames, bool $imageOnly = true, array $mimeTypes = [],
        bool $ordinaryChat = false, array $upload = []): string
    {
        $expected = json_encode(array_values($filenames), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $mimes = json_encode(array_values($mimeTypes), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $witness = json_encode($upload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        return self::wrap(str_replace(['__EXPECTED__', '__IMAGE_ONLY__', '__MIME_TYPES__', '__ORDINARY_CHAT__', '__UPLOAD__'],
            [$expected, $imageOnly ? 'true' : 'false', $mimes, $ordinaryChat ? 'true' : 'false', $witness], <<<'JS'
const expected=__EXPECTED__;
const imageOnly=__IMAGE_ONLY__;
const mimeTypes=__MIME_TYPES__;
const ordinaryChat=__ORDINARY_CHAT__;
const upload=__UPLOAD__;
if((ordinaryChat||upload.key)&&[...document.querySelectorAll(COMPOSER)].filter(visible).length>1)return {ok:false,code:'CHATGPT_EDITOR_AMBIGUOUS',input_count:0,matched_count:0,names:[]};
const composer=visibleOne(COMPOSER);if(!composer)return {ok:false,code:'CHATGPT_EDITOR_MISSING',input_count:0,matched_count:0,names:[]};
const form=composer.closest('form');if(!form)return {ok:false,code:'CHATGPT_EDITOR_FORM_MISSING',input_count:0,matched_count:0,names:[]};
const selectors=imageOnly
    ? ['input[type="file"][accept="image/*"]','input[data-testid="upload-photos-input"]','input[type="file"][accept*="image/"][accept*="video/"]']
    : ['input[type="file"]:not([accept])','input[type="file"][accept=""]','input[data-testid="upload-photos-input"]'];
const suffix=expected.length>1?'[multiple]':'';
const mimeByExtension={jpg:'image/jpeg',jpeg:'image/jpeg',png:'image/png',gif:'image/gif',webp:'image/webp',avif:'image/avif',svg:'image/svg+xml',bmp:'image/bmp',pdf:'application/pdf',txt:'text/plain',md:'text/markdown',json:'application/json',csv:'text/csv'};
const compatible=input=>{
    if(input.disabled||input.closest('fieldset[disabled]')||(expected.length>1&&!input.hasAttribute('multiple')))return false;
    const accepts=String(input.getAttribute('accept')||'').split(',').map(value=>value.trim().toLowerCase()).filter(Boolean);
    return !accepts.length||expected.every((name,index)=>{
        const lower=String(name).toLowerCase(),extension=lower.split('.').pop();
        const mime=String(mimeTypes[index]||mimeByExtension[extension]||'').toLowerCase();
        return accepts.some(type=>type==='*/*'||(type.startsWith('.')?lower.endsWith(type)
            :type.endsWith('/*')?mime.startsWith(type.slice(0,-1)):mime===type));
    });
};
const ownedInputs=[...document.querySelectorAll('input[type="file"]')].filter(input=>input.form===form);
const eligible=ownedInputs.filter(compatible);
const formSelector=form.id&&document.querySelectorAll('form[id="'+CSS.escape(form.id)+'"]').length===1
    ?'form[id="'+CSS.escape(form.id)+'"]':form.matches('[data-chatgpt-composer]')?'form[data-chatgpt-composer]':null;
const uniqueSelector=(input,selector)=>{
    const scoped=form.contains(input)&&formSelector?formSelector+' '+selector:selector;
    for(const query of [scoped,scoped+':not([disabled])']){
        const all=[...document.querySelectorAll(query)];
        if(all.length===1&&all[0]===input)return query;
    }
    // Ordinary root-to-conversation navigation can retain a hidden composer with
    // the same structural selectors. Use only the already ranked, compatible
    // current-form input's observed unique ID; never choose among owned peers.
    if(ordinaryChat&&input.id&&input.form===form){
        const query='input[type="file"][id="'+CSS.escape(input.id)+'"]';
        const all=[...document.querySelectorAll(query)];
        if(all.length===1&&all[0]===input)return query;
    }
    return null;
};
let inputSelector=null,inputCount=0;
for(const selector of selectors){
    const query=selector+suffix;
    const owned=eligible.filter(input=>input.matches(query));if(!owned.length)continue;
    inputCount=Math.max(inputCount,owned.length);
    if(owned.length===1)inputSelector=uniqueSelector(owned[0],query);
    if(inputSelector){inputCount=1;break;}
}
// Accept lists can change without changing the native upload capability. A fallback
// still requires one compatible owned input and a globally unique exact selector.
if(!inputSelector&&eligible.length===1){
    const input=eligible[0],accept=input.getAttribute('accept');
    let query='input[type="file"]'+suffix+(accept===null?':not([accept])':'[accept="'+CSS.escape(accept)+'"]');
    if(!form.contains(input)&&form.id)query+='[form="'+CSS.escape(form.id)+'"]';
    inputSelector=uniqueSelector(input,query);
    if(inputSelector)inputCount=1;
}
if(!inputSelector)inputCount=Math.max(inputCount,eligible.length);
const norm=value=>String(value||'').replace(/\s+/g,' ').trim();
// ChatGPT can rename previously uploaded images in either chat mode.
// Only accept that alias for our content-hashed image basenames, in this owned
// composer; unrelated names, extensions and duplicate cards remain invalid.
const expectedName=name=>{
    if(expected.includes(name))return name;
    const renamed=/^(codex-input-image-[a-f0-9]{16}) ?\([1-9][0-9]{0,5}\)(\.(?:png|jpg|gif|webp))$/.exec(name);
    const original=renamed?renamed[1]+renamed[2]:null;
    return original&&expected.includes(original)?original:null;
};
const accessibleName=el=>{
    const aria=norm(el.getAttribute('aria-label'));if(aria)return aria;
    const labelled=norm(el.getAttribute('aria-labelledby'));
    if(labelled){const text=labelled.split(/\s+/).map(id=>document.getElementById(id)?.textContent||'').join(' ');if(norm(text))return norm(text);}
    const title=norm(el.getAttribute('title'));if(title)return title;
    return norm(el.textContent);
};
const traySelector='[data-composer-attachments],[data-testid="composer-attachments"],[data-testid="composer-attachment-list"]';
const trays=[...form.querySelectorAll(traySelector)].filter(el=>!el.parentElement?.closest(traySelector)
    && !el.closest('[hidden],[aria-hidden="true"],[inert]'));
const tray=trays.length===1?trays[0]:null;
const groups=[...form.querySelectorAll('[role="group"]')].filter(visible).filter(row=>!tray?.contains(row));
const localPreviews=upload.key?[...form.querySelectorAll('img[src^="blob:"],img[src^="data:image/"]')]:[];
const previews=[...new Set([...trays.flatMap(row=>[...row.querySelectorAll('img')]),...localPreviews])]
    .filter(img=>visible(img)&&!composer.contains(img));
const decoded=img=>img.complete&&img.naturalWidth>0;
const cardSelector='[role="button"],button,[role="group"],[data-filename],[data-file-name]';
const candidates=tray?[...tray.querySelectorAll(cardSelector)].filter(visible):[];
const previewCard=img=>{
    const card=img.closest(cardSelector);
    return card&&form.contains(card)&&!composer.contains(card)?card:null;
};
const previewCards=previews.map(previewCard);
const namedCards=imageOnly&&tray?previews.filter(img=>tray.contains(img)&&decoded(img)).map(img=>{
    const card=previewCard(img);
    const values=[img.getAttribute('alt'),img.getAttribute('title')];
    if(card&&tray.contains(card))values.push(accessibleName(card),card.getAttribute('title'),card.getAttribute('data-filename'),card.getAttribute('data-file-name'));
    return [...new Set(values.map(norm).map(expectedName).filter(Boolean))];
}):[];
const names=[...groups,...candidates].map(accessibleName).filter(Boolean);
const provedNames=[...groups.map(accessibleName).map(expectedName),
    ...(imageOnly?namedCards.filter(proofs=>proofs.length===1).map(proofs=>proofs[0]):candidates.map(accessibleName).map(expectedName))];
const counts=expected.map(name=>provedNames.filter(actual=>actual===name).length);
const matched=counts.filter(count=>count===1).length;
const duplicate=counts.some(count=>count>1)||namedCards.some(proofs=>proofs.length>1);
const busySelector='[aria-busy="true"],[role="progressbar"],progress,[class*="animate-spin"]';
const errorSelector='[role="alert"],[aria-invalid="true"],[data-upload-error="true"]';
const hasState=(row,selector)=>row.matches(selector)&&visible(row)||[...row.querySelectorAll(selector)].some(visible);
const uploadRoots=trays.length?trays:[...new Set(previewCards.filter(Boolean))];
const pending=[...uploadRoots,...groups.filter(row=>expectedName(accessibleName(row)))].some(row=>hasState(row,busySelector));
const uploadError=uploadRoots.some(row=>hasState(row,errorSelector));
const present=Math.max(previews.length,candidates.filter(row=>expectedName(accessibleName(row))).length,matched);
const selectedFiles=ownedInputs.some(input=>(input.files?.length??0)>0);

// A changed preview layout can omit every filename. Allow that layout only after
// our exact native file selection into this same, previously empty composer.
const selectionSlot='__rcmakerAttachmentSelection';
const current=globalThis[selectionSlot];
const sameSelection=!!upload.key&&current?.key===upload.key&&current.form===form
    && expected.length===current.names.length&&expected.every((name,index)=>name===current.names[index]);
const received=sameSelection&&current.received===true;
let armed=sameSelection&&!current.received;
if(imageOnly&&upload.key&&Array.isArray(upload.byte_sizes)&&upload.byte_sizes.length===expected.length
    && upload.byte_sizes.every(size=>Number.isInteger(size)&&size>0)&&inputSelector&&present===0
    && trays.length<=1&&!pending&&!uploadError&&!selectedFiles&&!received){
    const input=document.querySelectorAll(inputSelector)[0];
    if(input?.form===form&&(!armed||current.input!==input)){
        current?.release();
        const selection={key:upload.key,form,input,names:expected,received:false};
        const inputChanged=event=>{
            if(!event.isTrusted||event.target?.form!==form||event.target?.type!=='file')return;
            const files=[...event.target.files];
            selection.received=event.target===input&&files.length===expected.length&&files.every((file,index)=>
                file.name===expected[index]&&file.size===upload.byte_sizes[index]);
        };
        const otherFiles=event=>{
            if(form.contains(event.target)&&(event.dataTransfer?.files.length||event.clipboardData?.files.length))selection.received=false;
        };
        selection.release=()=>{
            document.removeEventListener('change',inputChanged,true);
            document.removeEventListener('drop',otherFiles,true);
            document.removeEventListener('paste',otherFiles,true);
        };
        document.addEventListener('change',inputChanged,true);
        document.addEventListener('drop',otherFiles,true);
        document.addEventListener('paste',otherFiles,true);
        globalThis[selectionSlot]=selection;
        armed=true;
    }
}
const sources=new Set(previews.map(img=>img.currentSrc||img.getAttribute('src')).filter(Boolean));
const ownedPreviews=tray?previews.every(img=>tray.contains(img)):previewCards.every(Boolean)&&new Set(previewCards).size===previews.length;
const batchReady=imageOnly&&received&&ownedPreviews&&previews.length===expected.length&&sources.size===expected.length&&previews.every(decoded);
const alerts=[...document.querySelectorAll('[role="alert"]')].filter(visible).map(el=>norm(el.innerText||el.textContent)).filter(Boolean).slice(-5);
return {ok:(matched===expected.length||batchReady)&&trays.length<=1&&!duplicate&&!pending&&!uploadError&&(!imageOnly||previews.length<=expected.length),
    input_count:inputCount,input_selector:inputSelector,
    owned_input_count:ownedInputs.length,compatible_input_count:eligible.length,
    matched_count:matched,expected_count:expected.length,preview_count:previews.length,present_count:present,
    native_input_observed:received,image_upload_armed:armed,input_has_files:selectedFiles,
    duplicate,upload_pending:pending,upload_error:uploadError,names:names.slice(-20),alerts};
JS));
    }

    /** Focus the exact active send button so CDP Enter follows ChatGPT's native keyboard path. */
    public static function focusSendExpression(bool $steering = false, string $steeringMarker = ''): string
    {
        return self::wrap(str_replace(['__STEERING__', '__MARKER__'], [$steering ? 'true' : 'false',
            json_encode($steeringMarker, JSON_THROW_ON_ERROR)], <<<'JS'
const composer=visibleOne(COMPOSER);if(!composer)return {ok:false,code:'CHATGPT_EDITOR_MISSING'};
if(__STEERING__&&[...document.querySelectorAll(COMPOSER)].filter(visible).length!==1)return {ok:false,code:'CHATGPT_EDITOR_AMBIGUOUS'};
const marker=__MARKER__;
if(marker&&!composerText(composer).includes(marker))return {ok:false,code:'CHATGPT_EDITOR_VERIFY_FAILED'};
const buttons=composerSendButtons(composer);
if(buttons.length!==1)return {ok:false,code:buttons.length?'CHATGPT_SEND_BUTTON_AMBIGUOUS':'CHATGPT_SEND_BUTTON_MISSING'};
const button=buttons[0];
if(__STEERING__&&(button===generationStop()||generationStopConfirmation().present))return {ok:false,code:'CHATGPT_SEND_NOT_READY'};
if(button.disabled||button.getAttribute('aria-disabled')==='true')return {ok:false,code:'CHATGPT_SEND_DISABLED'};
button.focus();return {ok:document.activeElement===button,code:document.activeElement===button?null:'CHATGPT_SEND_FOCUS_FAILED'};
JS));
    }

    public static function sendExpression(): string
    {
        return self::wrap(<<<'JS'
const composer=visibleOne(COMPOSER);if(!composer)return {ok:false,code:'CHATGPT_EDITOR_MISSING'};
const buttons=composerSendButtons(composer);
if(buttons.length!==1)return {ok:false,code:buttons.length?'CHATGPT_SEND_BUTTON_AMBIGUOUS':'CHATGPT_SEND_BUTTON_MISSING'};
const button=buttons[0];
if(button.disabled||button.getAttribute('aria-disabled')==='true')return {ok:false,code:'CHATGPT_SEND_DISABLED'};
button.click();return {ok:true};
JS);
    }

    /** Click once only while the checked draft, temporary document and native send button still agree. */
    public static function submitComposerSuggestionExpression(string $modelUrl, string $prompt, string $id): string
    {
        return self::wrap(strtr(<<<'JS'
const origin=new URL(__MODEL_URL__).origin;
if(location.origin!==origin||location.pathname!=='/'||!temporaryChatPage(location.pathname,location.search)
    ||userTurns().length!==0||assistantTurns().length!==0||generationStop())return {state:'rejected'};
const composers=[...document.querySelectorAll(COMPOSER)].filter(visible);
if(composers.length!==1||generationStopConfirmation().present)return {state:'waiting'};
const composer=composers[0];
if(composerText(composer)!==__PROMPT__.replace(/\u00a0/g,' '))return {state:'rejected'};
if(window.__rcmakerComposerSuggestion)return {state:'rejected'};
const buttons=composerSendButtons(composer);
if(buttons.length!==1||buttons[0].disabled||buttons[0].getAttribute('aria-disabled')==='true')return {state:'waiting'};
window.__rcmakerComposerSuggestion=__ID__;
buttons[0].click();
return {state:'submitted'};
JS, [
            '__MODEL_URL__'=>json_encode($modelUrl, JSON_THROW_ON_ERROR),
            '__PROMPT__'=>json_encode($prompt, JSON_THROW_ON_ERROR),
            '__ID__'=>json_encode($id, JSON_THROW_ON_ERROR),
        ]));
    }

    /** Require the marker written with the click before reading a reply from that same document. */
    public static function composerSuggestionResponseExpression(string $id): string
    {
        return 'window.__rcmakerComposerSuggestion === ' . json_encode($id, JSON_THROW_ON_ERROR)
            . ' ? (' . self::responseExpression([], []) . ') : null';
    }

    /**
     * Inspect native permission UI for the configured connector, without approving it.
     * Other Apps are reported separately; their request details cannot identify this connector.
     * @return string DOM expression returning a document-local confirmation ID and action readiness.
     */
    public static function toolConfirmationExpression(string $connectorName): string
    {
        return self::toolPermissionExpression($connectorName, '');
    }

    /**
     * Click Always allow only on the exact card just observed, once per physical card.
     * @param string $confirmationId Document-local ID returned by toolConfirmationExpression().
     * @return string DOM expression; clicked means submitted, never proof that permission was saved.
     */
    public static function approveToolConfirmationExpression(string $connectorName, string $confirmationId): string
    {
        if ($confirmationId === '') throw new \InvalidArgumentException('A tool confirmation ID is required.');
        return self::toolPermissionExpression($connectorName, $confirmationId);
    }

    /** Share structural recognition between read-back and activation; never dispatch a global Enter. */
    private static function toolPermissionExpression(string $connectorName, string $confirmationId): string
    {
        $args = json_encode(['name'=>$connectorName, 'id'=>$confirmationId],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        return self::wrap(str_replace('__PERMISSION__', $args, <<<'JS'
const permission=__PERMISSION__;
const norm=value=>String(value||'').replace(/\s+/g,' ').trim();
const text=el=>norm(el.innerText||el.textContent||'');
const excluded='pre,code,.markdown,.prose,[data-user-message-bubble],[data-message-author-role="user"],[data-conversation-role="user"],[data-markdown-text-style]';
const rendered=el=>visible(el)&&!el.closest('[hidden],[inert],[aria-hidden="true"]');
const native=el=>rendered(el)&&!el.closest(excluded);
const buttons=el=>[...el.querySelectorAll('button,[role="button"]')].filter(rendered);
const label=el=>{
    const copy=el.cloneNode(true);
    copy.querySelectorAll('kbd,svg,[aria-hidden="true"]').forEach(node=>node.remove());
    return norm(el.getAttribute('aria-label')||copy.textContent);
};
const key=(el,pattern)=>pattern.test(norm(el.getAttribute('aria-keyshortcuts')))
    ||[...el.querySelectorAll('kbd')].some(node=>pattern.test(text(node)));
// Bind the native card's leading connector identity, never a later request/detail
// leaf that happens to mention the configured connector's name.
const connectorHeader=el=>[...el.querySelectorAll('*')].find(node=>
    !node.closest('form,svg,pre,code')&&rendered(node)&&node.childElementCount===0&&text(node)!=='');
const named=el=>{const header=connectorHeader(el);return permission.name!==''&&!!header&&text(header)===norm(permission.name);};
const legacyNamed=el=>{
    const header=connectorHeader(el),titles=[header?text(header):''];
    if(el.matches('[role="dialog"],[role="alertdialog"]')&&!el.matches('[data-codex-approval-surface]'))titles.push(el.getAttribute('aria-label'));
    return titles.map(norm).some(title=>[
    `Allow ChatGPT to use ${permission.name}?`,`允许 ChatGPT 使用 ${permission.name} 吗？`,
    `允许 ChatGPT 使用 ${permission.name} 吗?`,`允许 ChatGPT 使用 ${permission.name}？`
    ].includes(title));
};
// Native permission UI has a deny/Escape action and an Enter action paired with
// a menu. The remaining action is persistent. Labels, CSS classes and order vary.
const shape=el=>{
    const forms=[...el.querySelectorAll('form')].filter(rendered);
    if(forms.length!==1)return null;
    const form=forms[0],all=buttons(form);
    const menus=all.filter(button=>button.getAttribute('aria-haspopup')==='menu');
    const deny=all.filter(button=>key(button,/^(?:Esc|Escape)$/i));
    const once=all.filter(button=>key(button,/^(?:Enter|Return|↵|⏎)$/i));
    if(menus.length!==1||deny.length!==1||once.length!==1||deny[0]===once[0])return null;
    const split=menus[0].parentElement;
    if(!split||split===form||!split.contains(once[0])||split.contains(deny[0])
        ||buttons(split).length!==2)return null;
    const persistent=all.filter(button=>!menus.includes(button)&&!deny.includes(button)&&!once.includes(button));
    if(persistent.length>1||persistent.some(button=>split.contains(button)||button.hasAttribute('aria-haspopup')
        ||button.hasAttribute('aria-keyshortcuts')||button.querySelector('kbd')))return null;
    return {button:persistent[0]||null,kind:'native-structure'};
};
const selector='[data-codex-approval-surface],[data-testid="tool-approval-card"]';
let cards=[...document.querySelectorAll(selector)].filter(native);
// Tolerate a renamed card tag/marker only when the complete native form shape
// and exact connector header agree. Never search arbitrary prose for Allow text.
for(const form of document.querySelectorAll('form')){
    if(!native(form)||form.closest(selector)||!shape(form.parentElement))continue;
    let parent=form.parentElement;
    for(let depth=0;parent&&depth<3;depth++,parent=parent.parentElement){
        if(parent===document.body||!native(parent)||parent.querySelectorAll('form').length!==1)break;
        if(named(parent)&&shape(parent)){cards.push(parent);break;}
    }
}
// Retain old native dialogs, with explicit persistent labels only as a fallback.
for(const dialog of document.querySelectorAll('[role="dialog"],[role="alertdialog"]')){
    if(!native(dialog)||dialog.querySelector(selector)||dialog.closest(selector))continue;
    const titles=[dialog.getAttribute('aria-label'),...[...dialog.querySelectorAll('h1,h2,h3,[role="heading"]')].map(text)].map(norm);
    if(named(dialog)||titles.some(title=>[
        `Allow ChatGPT to use ${permission.name}?`,`允许 ChatGPT 使用 ${permission.name} 吗？`,
        `允许 ChatGPT 使用 ${permission.name} 吗?`,`允许 ChatGPT 使用 ${permission.name}？`
    ].includes(title)))cards.push(dialog);
}
cards=[...new Set(cards)].filter(el=>!cards.some(other=>other!==el&&el.contains(other)));
const own=cards.filter(card=>named(card)||legacyNamed(card));
const foreign=cards.filter(card=>!own.includes(card)&&!!connectorHeader(card)&&!!shape(card));
const unknown=cards.filter(card=>!own.includes(card)&&!foreign.includes(card));
// Other Apps can request approval in the same ChatGPT generation. Their forms
// must neither count as duplicate RCMAKER cards nor receive RCMAKER's consent.
if(own.length>0&&unknown.length===0)cards=own;
const base={visible:cards.length>0,dialog_count:cards.length,persistent_count:0,ready:false,clicked:false,pending:false};
if(location.origin!=='https://chatgpt.com'||permission.name==='')return {...base,code:'scope_mismatch'};
if(own.length===0&&foreign.length>0&&unknown.length===0)return {...base,foreign_count:foreign.length,code:'other_connector'};
if(cards.length!==1)return {...base,code:cards.length?'ambiguous':'absent'};
const card=cards[0];
if(!named(card)&&!legacyNamed(card))return {...base,code:'connector_mismatch'};
const registryKey=Symbol.for('rcmaker.tool.permission');
const registry=globalThis[registryKey]??={cards:new WeakMap(),next:0,epoch:Date.now()+':'+Math.random().toString(36).slice(2)};
let state=registry.cards.get(card);
if(!state){state={id:registry.epoch+':'+(++registry.next),name:permission.name,clicked:false};registry.cards.set(card,state);}
const result={...base,confirmation_id:state.id,pending:state.clicked};
if(permission.id&&permission.id!==state.id)return {...result,code:'changed'};
if(state.name!==permission.name)return {...result,code:'connector_mismatch'};
if(state.clicked)return {...result,code:'pending'};
let action=shape(card);
if(!action&&!card.matches('[data-codex-approval-surface]')&&!card.querySelector('form')){
    const all=buttons(card);
    const always=all.filter(button=>/^(?:Always allow|始终允许|總是允許|总是允许|一直允许)$/i.test(label(button)));
    const once=all.filter(button=>/^(?:Allow(?: once)?|Allow for this time|允许|允许一次|仅允许一次|本次允许)$/i.test(label(button)));
    const deny=all.filter(button=>/^(?:Deny|拒绝|不允许)$/i.test(label(button)));
    if(always.length===1&&once.length===1&&deny.length===1
        &&all.every(button=>always.includes(button)||once.includes(button)||deny.includes(button)||button.hasAttribute('aria-haspopup')))
        action={button:always[0],kind:'native-label-fallback'};
}
if(!action)return {...result,code:'unrecognized'};
if(!action.button)return {...result,code:'persistent_unavailable'};
const button=action.button;
const ready=!button.disabled&&button.getAttribute('aria-disabled')!=='true'&&!button.closest('fieldset[disabled]');
const snapshot={...result,persistent_count:1,ready,recognition:action.kind,code:state.clicked?'pending':ready?'ready':'disabled'};
if(!permission.id||state.clicked||!ready)return snapshot;
// Mark before click: a lost CDP acknowledgement must read back, not approve again.
state.clicked=true;
button.click();
return {...snapshot,clicked:true,pending:true,ready:false,code:'submitted'};
JS));
    }

    /**
     * A DOM turn ID is safe to bind only when it is not a positional selector fallback.
     * @param string $identity Assistant ID returned by the DOM probe.
     * @return bool Whether the ID can anchor later observations.
     */
    public static function isStableAssistantId(string $identity): bool
    {
        return $identity !== '' && $identity !== 'group:assistant:'
            && preg_match('/^(?:conversation-turn-\d+|turn-\d+)$/D', $identity) !== 1;
    }

    /**
     * Keep the assistant ID first bound to this submission; a later node cannot replace it.
     * @param string $boundIdentity Previously bound ID, or empty before the first assistant appears.
     * @param array $snapshot Current response DOM observation.
     * @return string Bound ID, or empty while no stable assistant is visible.
     */
    public static function assistantIdentityForSnapshot(string $boundIdentity, array $snapshot): string
    {
        if ($boundIdentity !== '') return $boundIdentity;
        $candidate = (string) ($snapshot['response_id'] ?? '');
        return !empty($snapshot['response_present']) && self::isStableAssistantId($candidate) ? $candidate : '';
    }

    /**
     * Observe the fenced turn's visible response, including DIL messages with exact renderer references.
     * Later public phases may lose legacy assistant-role/search-unit wrappers; matching selection,
     * copy-source and DIL message IDs prove their origin without accepting arbitrary page prose.
     * Native stream errors stay scoped UI chrome; quoted alerts remain content and active
     * native recovery chrome is returned only as transport_recovery_visible metadata.
     * A previously bound UUID group can retain its matching native user bubble after
     * older baseline groups are virtualized away.
     * A new group wrapper may retain the bound answer through its unique native inner
     * message anchor, but never through another user's group or model-authored markup.
     * The first ordinary submission can also retain its identity through ChatGPT's
     * optimistic local-conversation remount, using same-document native conversation/message evidence.
     * A first Temporary Chat can promote an optimistic UUID group inside its native
     * local conversation. The original user bubble's visible start must still match.
     * @param array $baselineUserIds User identities captured before submitting this generation.
     * @param array $baselineAssistantIds Historical assistants excluded from the current answer.
     * @param string $continuationMarker Exact current continuation marker, or empty for initial work.
     * @param string $boundResponseId Previously observed assistant identity; empty before first binding.
     * @param bool $legacyCitations Preserve bytes when resuming a generation with already published old citation markup.
     * @param bool $regularRecovery Accept an owned native stream-error Retry card in ordinary mode only.
     * @param string $temporarySubmission Current physical temporary response ID, scoped to this document.
     * @param bool $acceptedTemporarySubmission Ledger confirms this physical send on the current document.
     * @param bool $compactionSourceIdle Observe the primary idle control while draining a checkpoint's source.
     * @param string $steeringMarker Marker in the new physical steering message, required to bind its reply.
     * @param bool $steeringConnectorStarted The exact fenced revision's rotated Connector token has started.
     * @return string Read-only CDP expression yielding response/progress/terminal observations.
     */
    public static function responseExpression(array $baselineUserIds, array $baselineAssistantIds,
        string $continuationMarker = '', string $boundResponseId = '', bool $legacyCitations = false,
        string $initialBindingMarker = '', bool $regularRecovery = false, string $temporarySubmission = '',
        bool $acceptedTemporarySubmission = false, bool $compactionSourceIdle = false, string $steeringMarker = '',
        bool $steeringConnectorStarted = false): string
    {
        $users = json_encode(array_values($baselineUserIds), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $assistants = json_encode(array_values($baselineAssistantIds), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $userCount = count($baselineUserIds);
        $assistantCount = count($baselineAssistantIds);
        $marker = json_encode($continuationMarker, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $bound = json_encode($boundResponseId, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $initialBinding = json_encode($initialBindingMarker, JSON_THROW_ON_ERROR);
        $temporary = json_encode($temporarySubmission, JSON_THROW_ON_ERROR);
        $steering = json_encode($steeringMarker, JSON_THROW_ON_ERROR);
        $body = <<<'JS'
const beforeUsers=new Set(__USERS__);const beforeAssistants=new Set(__ASSISTANTS__);
const beforeUserCount=__USER_COUNT__;const beforeAssistantCount=__ASSISTANT_COUNT__;
const expectedContinuationMarker=__MARKER__,boundResponseId=__BOUND__;
const expectedSteeringMarker=__STEERING_MARKER__;
const expectedInitialBinding=__INITIAL_BINDING__;
const users=userTurns().map((el,i)=>({el,id:turnId(el,i,'user')}));
const assistants=assistantTurns().map((el,i)=>({el,id:turnId(el,i,'assistant')}));
// Long Temporary Chats can virtualize the oldest turn while appending the newest one. In that
// transition the visible cardinality stays constant (for example u1,u2 -> u2,u3), so counts alone
// cannot prove submission. Prefer ChatGPT's stable turn identities when available, and use count
// growth only for weak fallback identities such as conversation-turn-N / turn-N.
const strong=id=>typeof id==='string'&&id!==''&&id!=='group:assistant:'&&id!=='group:user:'
    &&!/^conversation-turn-\d+$/.test(id)&&!/^turn-\d+$/.test(id);
const identityUsers=users.filter(entry=>strong(entry.id)&&!beforeUsers.has(entry.id));
const identityAssistants=assistants.filter(entry=>strong(entry.id)&&!beforeAssistants.has(entry.id));
const continuationUser=expectedContinuationMarker?users.findLast(entry=>String(entry.el.innerText||entry.el.textContent||'').includes(expectedContinuationMarker)):null;
const after=(left,right)=>Boolean(left&&right&&(left.compareDocumentPosition(right)&Node.DOCUMENT_POSITION_FOLLOWING));
const lastUser=users.at(-1)||null;
const countGrowthUser=users.length>beforeUserCount&&lastUser&&!beforeUsers.has(lastUser.id)?lastUser:null;
const uniqueUser=identityUsers.length===1?identityUsers[0]:null;
const baselineAssistant=assistants.filter(entry=>beforeAssistants.has(entry.id)).at(-1)||null;
const baselineVisible=users.some(entry=>beforeUsers.has(entry.id))||!!baselineAssistant;
const reorderedAgent=uniqueUser&&identityAssistants.length===1
    &&identityAssistants[0].el.closest('[data-content-search-turn-key]')?.querySelector('[data-chatgpt-agent-turn-start]')
    &&after(identityAssistants[0].el,uniqueUser.el);
// A changed ID alone can be an old turn remount. With stable visible cardinality,
// require an old anchor or the agent renderer's known assistant-before-user order.
const identityUser=uniqueUser&&((baselineVisible&&(!baselineAssistant||after(baselineAssistant.el,uniqueUser.el)))||reorderedAgent)
    ?uniqueUser:null;
// A known native reply group still owns its same user bubble after older groups unmount.
// Require the exact bound UUID, shared native element and one new latest user.
const boundGroups=/^group:assistant:[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/i.test(boundResponseId)
    &&!beforeAssistants.has(boundResponseId)?assistants.filter(entry=>entry.id===boundResponseId):[];
const boundGroupUser=uniqueUser===lastUser&&uniqueUser&&boundGroups.length===1
    &&uniqueUser.id==='group:user:'+boundResponseId.slice('group:assistant:'.length)
    &&uniqueUser.el===boundGroups[0].el
    &&!uniqueUser.el.closest('.markdown,[data-markdown-text-style],pre,code,blockquote,[data-user-message-bubble]')?uniqueUser:null;
// During a live steer the old stream can still create or remount an assistant row.
// Require the uniquely marked, latest native user bubble before binding its reply.
const markedUser=expectedSteeringMarker?markedSteeringUser(expectedSteeringMarker):null;
// A saved reply can render a new prompt without the steering header. Only a
// proven new Connector start may bind a distinct native group beyond the last
// original user. An inline update still needs its exact rendered boundary.
const connectorSteeringUser=expectedSteeringMarker&&!markedUser&&__STEERING_CONNECTOR_STARTED__
    ?separateSteeringUser(users,beforeUsers,beforeAssistants,boundResponseId):null;
const steeringUser=markedUser&&!beforeUsers.has(markedUser.id)?markedUser:connectorSteeringUser;
const steeringResponse=!!expectedSteeringMarker&&!continuationUser;
const newUser=continuationUser||(expectedSteeringMarker?steeringUser:(countGrowthUser||identityUser||boundGroupUser));
const initialBindingWitness=!!expectedInitialBinding&&!!newUser&&[newUser.el?.innerText,newUser.el?.textContent].some(t=>String(t||'').includes('<rcmaker_chat_binding>'+expectedInitialBinding+'</rcmaker_chat_binding>'));
const answerCandidates=newUser?assistants.filter(entry=>after(newUser.el,entry.el)&&!beforeAssistants.has(entry.id)):[];
// The current ChatGPT renderer can virtualize the original user bubble after
// Connector tool results while keeping the new assistant message visible.
// A stable assistant identity absent from the pre-submit baseline is still
// sufficient on this fenced task page; never pick an old baseline answer.
// Agent pages can place the new assistant search unit before the user's search
// unit in DOM order, even though both have stable fresh identities. The exact
// baseline still fences out historical answers; accept that new assistant when
// the current user was observed, or when the user bubble was virtualized away.
const sameGroupResponseId=newUser?.id.startsWith('group:user:')
    ?'group:assistant:'+newUser.id.slice('group:user:'.length):null;
const sameGroupAnswers=sameGroupResponseId?assistants.filter(entry=>entry.id===sameGroupResponseId&&!beforeAssistants.has(entry.id)):[];
const unboundAnswer=expectedSteeringMarker&&!newUser?null:sameGroupResponseId?(sameGroupAnswers.length===1?sameGroupAnswers[0]:null)
    :answerCandidates.length===1?answerCandidates[0]
        :(!expectedSteeringMarker&&(newUser||users.length===0)&&identityAssistants.length===1?identityAssistants[0]:null);
const temporarySubmission=__TEMPORARY_SUBMISSION__;
const initialTemporary=temporarySubmission&&!expectedContinuationMarker&&beforeUsers.size===0&&beforeAssistants.size===0
    &&users.length===1&&assistants.length===1&&unboundAnswer?.el===newUser?.el
    &&temporaryChatPage(location.pathname,location.search);
const initialRegular=expectedInitialBinding&&!expectedContinuationMarker&&beforeUsers.size===0&&beforeAssistants.size===0
    &&users.length===1&&assistants.length===1&&unboundAnswer?.el===newUser?.el
    &&!temporaryChatPage(location.pathname,location.search);
const boundMatches=boundResponseId?assistants.filter(entry=>entry.id===boundResponseId):[];
const promoted=boundMatches.length===0
    ?promotedAssistant(assistants,beforeAssistants,boundResponseId,sameGroupResponseId)
        ||remountedInitialAssistant(assistants,beforeAssistants,boundResponseId,expectedInitialBinding,beforeUsers,users)
        ||(initialTemporary&&boundResponseId
            ?observeNativeInitialGroup(temporarySubmission,boundResponseId,unboundAnswer,__ACCEPTED_TEMPORARY_SUBMISSION__):null)
        ||(initialRegular&&boundResponseId
            ?observeNativeInitialGroup(expectedInitialBinding,boundResponseId,unboundAnswer,false,true):null):null;
// The native steer request can add an inline user unit to the same renderer group.
// Treat only the suffix after that unit as this submission's reply, even if the group
// already had an answer before the send. A separately rendered follow-up still works.
const steeringGroup=steeringResponse&&steeringUser!==connectorSteeringUser?steeringUser?.el.closest('[data-turn-key]'):null;
const groupedSteeringAnswer=steeringGroup&&steeringUser&&[...steeringGroup.querySelectorAll(
    '[data-chatgpt-agent-turn-start],[data-content-search-unit-key$=":assistant"],[data-message-author-role="assistant"],[data-conversation-role="assistant"]')]
    .some(node=>afterSteeringUser(steeringUser,node))
    ?{el:steeringGroup,id:turnId(steeringGroup,0,'assistant')}:null;
const answer=steeringResponse?(steeringUser?groupedSteeringAnswer||unboundAnswer:null)
    :boundResponseId?(boundMatches.length===1?boundMatches[0]:promoted):unboundAnswer;
const inlineSteeringUser=groupedSteeringAnswer?steeringUser:null;
const answerNodes=(root,selector)=>[...root.querySelectorAll(selector)]
    .filter(node=>!inlineSteeringUser||afterSteeringUser(inlineSteeringUser,node));
if(initialTemporary&&(!boundResponseId||boundMatches.length===1)){
    observeNativeInitialGroup(temporarySubmission,boundResponseId,unboundAnswer);
}
// Cache only a native group actually observed with both roles after submission.
// The same response may not adopt a different conversation or answer later.
if(temporarySubmission&&temporaryChatPage(location.pathname,location.search)
    &&/^\/c\/[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/i.test(location.pathname)
    &&answer&&newUser&&answer.id===sameGroupResponseId&&sameGroupAnswers.length===1
    &&/^group:assistant:[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/i.test(answer.id)){
    const key=Symbol.for('rcmaker.temporary.response');
    if(globalThis[key]?.source!==temporarySubmission){
        globalThis[key]={source:temporarySubmission,url:String(location.href||''),assistant:answer.id};
    }
}
// Keep one document-local native response anchor for the first ordinary send.
// This does not infer acceptance or ownership: stop callers still require the
// durable accepted submission, current task fence and freshly verified account.
// Never seed it from a historical answer, prose, an assistant quote or a count alone.
if(!steeringResponse&&expectedInitialBinding&&beforeUsers.size===0&&beforeAssistants.size===0&&answer
    &&strong(answer.id)
    &&!new URLSearchParams(location.search).has('temporary-chat')){
    const key=Symbol.for('rcmaker.initial.response'),prior=globalThis[key];
    const url=String(location.href||'');
    const nativeId=turnId(answer.el,assistants.findIndex(entry=>entry.el===answer.el),'assistant');
    if(!prior)globalThis[key]={source:expectedInitialBinding,url,assistant:nativeId};
    else if(prior.source===expectedInitialBinding&&initialResponseUrlMatches(prior.url,url)){
        prior.url=url;prior.assistant=nativeId;
    }
    if(initialRegular&&(!boundResponseId||boundMatches.length===1)){
        observeNativeInitialGroup(expectedInitialBinding,boundResponseId,unboundAnswer,false,true);
    }
}
const running=!!generationStop();
// An empty composer normally disables Send after generation. Its visible semantic
// identity, not enabledness, is the idle-state witness; Stop always wins above.
const endComposer=visibleOne(COMPOSER);
const endSend=endComposer?composerSendButtons(endComposer):[];
const sendButtonVisible=endSend.length===1&&endSend[0].getAttribute('data-testid')!=='stop-button'
    &&!/^(?:Stop|Stop generating|停止|停止生成)$/i.test(String(endSend[0].getAttribute('aria-label')||'').trim());
const endForm=endComposer?.closest('form')||null;
// An empty composer replaces Send with one primary voice action. Its label is
// localized and can change independently of the control shape, so prefer the native primary
// action structure. Retain the observed labels only as compatibility for older renderers.
const structuralIdleActions=endForm?[...endForm.querySelectorAll('button[type="button"]')].filter(button=>visible(button)
    &&button.getAttribute('data-testid')!=='stop-button'&&button.getAttribute('data-testid')!=='send-button'
    &&!button.hasAttribute('aria-haspopup')&&!button.hasAttribute('data-composer-navigation-target')
    &&button.classList.contains('bg-composer-primary')&&!!button.querySelector('svg.icon-primary-action')):[];
const legacyVoiceActions=endForm?[...endForm.querySelectorAll('button[aria-label]')].filter(button=>visible(button)
    &&/^(?:开始语音|開始語音|Start voice(?: mode)?|Use voice mode)$/i.test(String(button.getAttribute('aria-label')||'').trim())):[];
const recoveryIdleButtonVisible=__RECOVERY_IDLE__&&[...document.querySelectorAll(COMPOSER)].filter(visible).length===1
    &&!!endForm&&(structuralIdleActions.length===1
        ||(structuralIdleActions.length===0&&legacyVoiceActions.length===1));
let markdown='';let markdownSegments=[];let metricCardLegacy=null;let visibleText='';let responseHtml='';let completion=false;let responsePresent=false;let contentPresent=false;let answerRootCount=0;let commentaryRootCount=0;let artifactCandidates=[];let commentaryBlocks=[];let stoppedThinkingVisible=false;let transportRecoveryVisible=false;
if(answer){
    responsePresent=true;
    // This localized native recovery panel is transport chrome, not model-authored progress.
    // It can coexist with active backend tools; its presence never stops or retries this turn.
    // Agent Activity precedes the final assistant search unit. Both belong to the same
    // response, and newer DIL responses may lack the legacy .markdown class.
    const rootSelector='.markdown,[data-markdown-text-style],[data-message-author-role="assistant"] .puik-root.not-markdown > [class*="_DilResponseRoot"]';
    const activityContainers=answerNodes(answer.el,'[data-chatgpt-agent-turn-start]')
        .map(marker=>marker.parentElement).filter(Boolean);
    const allMarkdown=answerNodes(answer.el,rootSelector)
        .filter(candidate=>!candidate.parentElement?.closest(rootSelector))
        .filter(candidate=>{
            if(!answer.el.hasAttribute('data-content-search-turn-key')&&!answer.el.hasAttribute('data-turn-key'))return true;
            const unit=candidate.closest('[data-content-search-unit-key]');
            return unit?(unit.matches('[data-content-search-unit-key$=":assistant"]')
                ||[...unit.children].some(child=>child.getAttribute('data-conversation-role')==='assistant'))
                :candidate.closest('[data-conversation-role="assistant"]')!==null
                    ||ownedAssistantMessageRoot(candidate,answer.el)
                    ||activityContainers.some(container=>container.contains(candidate));
        });
    const statuses=answerNodes(answer.el,'[data-streaming-response-status]');
    const firstStatus=statuses[0]||null;
    const activityRoots=allMarkdown.filter(candidate=>candidate.getAttribute('data-markdown-text-tone')==='tertiary'
        && !candidate.closest('[data-content-search-unit-key]')
        && activityContainers.some(container=>container.contains(candidate)));
    const commentary=allMarkdown.filter(candidate=>activityRoots.includes(candidate)
        ||(!candidate.closest('[data-content-search-unit-key]')
            && activityContainers.some(container=>container.contains(candidate)))
        ||candidate.closest('[data-streaming-response-status]')!==null
        ||candidate.closest('[data-testid^="cot-v5"]')!==null
        ||candidate.closest('.loading-shimmer')!==null
        ||candidate.closest('.aria-busy')!==null
        ||(firstStatus!==null&&Boolean(candidate.compareDocumentPosition(firstStatus)&Node.DOCUMENT_POSITION_FOLLOWING)));
    let roots=allMarkdown.filter(candidate=>!commentary.includes(candidate));
    const stoppedAnswerRoots=roots;
    // While generation is running ChatGPT may mount a transient assistant shell containing only
    // status text such as image-analysis progress. It can persist across several polls and then be
    // replaced wholesale by the real answer, so it must never become an irrevocable text prefix.
    if(allMarkdown.length===0&&!running){
        const fallback=answerNodes(answer.el,'[data-message-author-role="assistant"],[data-conversation-role="assistant"]')[0]
            ||(answer.el.hasAttribute('data-turn-key')?null:answer.el);
        if(fallback)roots=[fallback];
    }
    answerRootCount=roots.length;commentaryRootCount=commentary.length;
    // A cot-v5 Markdown block can be a public reasoning summary when ChatGPT actually
    // renders it. Check the whole ancestor chain for all progress text so hidden or
    // collapsed content is never relayed merely because its own box has dimensions.
    const publiclyVisible=root=>{
        if(!visible(root))return false;
        const box=root.getBoundingClientRect();
        for(let node=root;node&&answer.el.contains(node);node=node.parentElement){
            if(node.hasAttribute('hidden')||node.hasAttribute('inert')||node.getAttribute('aria-hidden')==='true')return false;
            const style=getComputedStyle(node);
            if(style.display==='none'||style.visibility==='hidden'||Number(style.opacity||1)===0)return false;
            if(node!==root&&/(?:hidden|clip)/.test(style.overflowX+' '+style.overflowY)){
                const clip=node.getBoundingClientRect();
                if(box.right<=clip.left||box.left>=clip.right||box.bottom<=clip.top||box.top>=clip.bottom)return false;
            }
        }
        return true;
    };
    const notHidden=root=>{
        for(let node=root;node&&answer.el.contains(node);node=node.parentElement){
            if(node.hasAttribute('hidden')||node.hasAttribute('inert')||node.getAttribute('aria-hidden')==='true')return false;
            const style=getComputedStyle(node);
            if(style.display==='none'||style.visibility==='hidden'||Number(style.opacity||1)===0)return false;
        }
        return true;
    };
    transportRecoveryVisible=answerNodes(answer.el,'.text-chatgpt-recovery')
        .some(node=>nativeRecoveryPanel(node)!==null&&publiclyVisible(node));
    roots=roots.filter(notHidden);
    answerRootCount=roots.length;
    // Forward only rendered public progress prose, never hidden chain-of-thought panels,
    // loading animations, action buttons or the final answer itself.
    commentaryBlocks=commentary.map((root,index)=>{
        const publicSummary=activityRoots.includes(root)||root.closest('[data-testid^="cot-v5"]')!==null;
        if(!publiclyVisible(root)||nativeRecoveryPanel(root)||root.closest('.loading-shimmer,.aria-busy'))return null;
        const anchor=root.closest('[data-item-anchor]')||root;
        const followingSibling=(()=>{for(let sibling=anchor.nextElementSibling;sibling;sibling=sibling.nextElementSibling){if(visible(sibling)&&String(sibling.innerText||sibling.textContent||'').trim())return true;}return false;})();
        // A following public status closes this prose even when no later answer paragraph exists yet.
        // Nested, hidden and native recovery chrome cannot settle model-authored progress.
        const followingStatus=statuses.some(next=>!root.contains(next)&&!next.contains(root)
            &&publiclyVisible(next)&&!nativeRecoveryPanel(next)&&after(root,next));
        const complete=!running||followingSibling||followingStatus||allMarkdown.some(next=>next!==root&&after(root,next));
        // Keep the visible latest prose in the observation even before another DOM node
        // appears. The transport may settle it as provisional public progress before a
        // tool boundary; this snapshot never claims generation or the paragraph is finished.
        const publicProse=!publicSummary&&!activityRoots.includes(root);
        const text=(complete||activityRoots.includes(root))?toMarkdown(root,false)
            :(publicProse?toMarkdown(root,true):'');
        return text?{key:answer.id+':commentary:'+index,text,complete,public_summary:publicSummary,
            public_status:activityRoots.includes(root),public_prose:publicProse}:null;
    }).filter(Boolean);
    // Status chrome and screen-reader announcements are not assistant messages.
    // Retain them only as boundary/terminal observations, independently of locale.
    // Public model-authored Markdown summaries remain in commentaryBlocks above.
    const overlaps=(node,group)=>group.some(root=>node===root||node.contains(root)||root.contains(node));
    visibleText=roots.map(root=>transcriptVisibleText(root).replace(/\u00a0/g,' ').trim()).filter(Boolean).join('\n\n');
    metricCardsObserved=false;
    markdown=roots.map(root=>toMarkdown(root,running)).filter(Boolean).join('\n\n');
    markdownSegments=semanticMarkdownSegments(roots,running,answer.id);
    if(metricCardsObserved){
        // Upgrade compatibility is decided by the runtime's exact published prefix,
        // not by a guessed version or by replaying a message. No extra browser read.
        legacyMetricCards=true;
        metricCardLegacy={markdown:roots.map(root=>toMarkdown(root,running)).filter(Boolean).join('\n\n'),
            markdown_segments:semanticMarkdownSegments(roots,running,answer.id)};
        legacyMetricCards=false;
    }
    responseHtml=roots.map(root=>String(withoutNativeRecovery(root).innerHTML||'')).join('');
    const pushArtifact=(href,filename,kind)=>{const existing=artifactCandidates.find(item=>item.filename===filename&&(item.href===href||item.href===''||href===''));if(existing){if(existing.href===''&&href!=='')existing.href=href;if(kind==='file_card')existing.kind='file_card';return;}artifactCandidates.push({href,filename,kind});};
    for(const anchor of roots.flatMap(root=>[...root.querySelectorAll('a')]).filter(visible)){
        const raw=String(anchor.getAttribute('href')||'').trim();
        const download=String(anchor.getAttribute('download')||'').trim();
        if(!artifactAnchor(anchor)||raw==='')continue;
        let href=raw;let base='';
        try{const url=new URL(raw,location.href);href=url.href;base=decodeURIComponent(url.pathname.split('/').filter(Boolean).at(-1)||'');}catch(_error){try{base=decodeURIComponent(raw.split(/[?#]/)[0].split('/').filter(Boolean).at(-1)||'');}catch(_ignored){}}
        const label=String(anchor.innerText||anchor.textContent||'').replace(/\s+/g,' ').trim();
        let filename=download||((base.includes('.')&&base.length<=180)?base:'')||((label&&label.length<=180)?label:'')||base||'artifact';
        filename=filename.replace(/[\r\n\t]/g,' ').trim().slice(0,180)||'artifact';
        pushArtifact(href,filename,'anchor');
    }
    const artifactRows=answerNodes(answer.el,'*').filter(row=>String(row.className||'').split(/\s+/).includes('group/artifact-row'));
    for(const row of artifactRows){
        const openers=[...row.querySelectorAll('button')].filter(button=>visible(button)&&String(button.className||'').split(/\s+/).includes('group/open-file'));
        if(openers.length!==1)continue;
        let filename=String(openers[0].getAttribute('aria-label')||'').replace(/[\r\n\t]/g,' ').trim();
        if(filename===''||filename.length>180)continue;
        pushArtifact('',filename,'file_card');
    }
    contentPresent=visibleText!==''||(markdown!==''&&roots.some(hasNonTextContent));
    const rendered=roots.length>0?roots[roots.length-1]:null;
    // The modern action bar may follow the answer search unit, but remains inside
    // the same stable assistant turn container. Never climb into another turn's controls.
    const actionHost=answer.el.closest('[data-turn-key],[data-content-search-turn-key],[data-turn-id],[data-turn-id-container]')||answer.el;
    const copies=answerNodes(actionHost,'button[data-testid="copy-turn-action-button"],.turn-action-controls button')
        .filter(button=>visible(button)&&!rendered?.contains(button)&&rendered!==null&&after(rendered,button));
    // Search-unit answers can have a plain Copy control in the immediately following sibling.
    // Keep that fallback local so another turn's action bar cannot complete this answer.
    const adjacent=answer.el.matches('[data-content-search-unit-key$=":assistant"]')?answer.el.nextElementSibling:null;
    const adjacentCopies=adjacent&&!adjacent.matches('[data-content-search-unit-key],[data-content-search-turn-key],[data-turn-key],[data-testid^="conversation-turn-"]')
        &&!adjacent.querySelector('[data-content-search-unit-key],[data-content-search-turn-key],[data-turn-key],[data-testid^="conversation-turn-"],.markdown,[data-markdown-text-style]')
        ?[...adjacent.querySelectorAll('button[aria-label]')].filter(button=>visible(button)
            &&/^(?:Copy|复制|複製)$/i.test(String(button.getAttribute('aria-label')||'').trim())):[];
    completion=rendered!==null&&(copies.length>0||adjacentCopies.length===1);
    // ChatGPT's terminal status must belong to this bound assistant turn. A quoted phrase in
    // the answer or public commentary is content, not evidence that generation stopped.
    // Match exact terminal labels from observed ChatGPT locale resources.
    const stoppedLabels=new Set([
        'ማሰብ ቆሟል','توقّف التفكير','Спря да мисли','চিন্তা থেমেছে','Razmišljanje prekinuto',
        'Pensament interromput','Přemýšlení zastaveno','Tænkning stoppet','Denken gestoppt',
        'Διακόπηκε η σκέψη','Stopped thinking','Dejó de pensar','Mõtlemine peatati',
        'فرایند فکر کردن متوقف شد','Ajattelu pysähtyi','Réflexion interrompue',
        'વિચાર કરવાનું બંધ થયું','सोचना बंद हो गया','Razmišljanje je zaustavljeno',
        'Gondolkodás leállítva','Մտածելու գործընթացը դադարեցվեց','Berhenti berpikir',
        'Hætti að hugsa','Elaborazione interrotta','思考を停止しました','ფიქრი შეწყდა',
        'Ойлану тоқтатылды','ಯೋಚನೆ ನಿಂತಿತು','생각 중지됨','Nustota mąstyti',
        'Pārtrauca domāt','Престана да размислува','ചിന്തിക്കുന്നത് നിർത്തി',
        'Бодохоо больсон','विचार करणे थांबवले','Berhenti berfikir',
        'စဉ်းစားမှု ရပ်သွားသည်','Sluttet å tenke','Het nadenken is gestopt',
        'ਸੋਚਣਾ ਰੁਕ ਗਿਆ','Przerwano myślenie','Pensamento interrompido',
        'Analiza s-a oprit','Рассуждение остановлено','Premýšľanie sa zastavilo',
        'Razmišljanje ustavljeno','Fikirka waa la joojiyay','Ndaloi së menduari',
        'Размишљање је прекинуто','Slutade att tänka','Imeacha kufikiri',
        'யோசனை நிறுத்தப்பட்டது','ఆలోచించడం ఆగింది','หยุดคิดแล้ว','Huminto sa pag-iisip',
        'Düşünme durdu','Обдумування зупинено','سوچنا بند کر دیا','Đã ngừng suy nghĩ',
        '已停止思考','已中斷思考','无法思考','無法思考'
    ]);
    const isStoppedLabel=value=>stoppedLabels.has(String(value||'').replace(/\s+/g,' ').trim());
    const userContentSelector='[data-user-message-bubble],[data-message-author-role="user"],[data-conversation-role="user"],[data-content-search-unit-key$=":user"]';
    const userContentRoots=[...answer.el.querySelectorAll(userContentSelector)];
    // This status can be painted in a background page without layout dimensions. Follow the
    // ancestor rendering chain instead of requiring a nonzero bounding box.
    const statusRendered=candidate=>{
        if(!candidate.isConnected)return false;
        for(let node=candidate;node;node=node.parentElement){
            const style=getComputedStyle(node);
            if(node.hidden||node.hasAttribute('inert')||node.getAttribute('aria-hidden')==='true'
                ||style.display==='none'||style.visibility==='hidden'||Number(style.opacity||1)===0)return false;
        }
        return true;
    };
    const isStoppedStatus=candidate=>{
        if(inlineSteeringUser&&!afterSteeringUser(inlineSteeringUser,candidate))return false;
        if(overlaps(candidate,stoppedAnswerRoots)||overlaps(candidate,commentary)||candidate.closest('pre,code,blockquote'))return false;
        // A grouped turn also contains its user's bubble; user-authored labels are never UI evidence.
        if(overlaps(candidate,userContentRoots)||candidate.closest(userContentSelector))return false;
        return statusRendered(candidate);
    };
    // Newer renderers expose a locale-independent terminal state on the exact owned turn.
    // Scope it to the bound answer ancestry so a historical cancelled turn cannot stop this one.
    const cancelledTurnState=[actionHost,...actionHost.querySelectorAll('[data-talvt-turn-state]')]
        .some(candidate=>String(candidate.getAttribute('data-talvt-turn-state')||'').toLowerCase()==='cancelled'
            &&(!inlineSteeringUser||afterSteeringUser(inlineSteeringUser,candidate))
            &&(candidate===actionHost||candidate.contains(answer.el)||answer.el.contains(candidate))
            &&statusRendered(candidate));
    stoppedThinkingVisible=!running&&cancelledTurnState;
    if(!stoppedThinkingVisible)stoppedThinkingVisible=[...answer.el.querySelectorAll('[aria-label]')]
        .some(candidate=>isStoppedLabel(candidate.getAttribute('aria-label'))&&isStoppedStatus(candidate));
    if(!stoppedThinkingVisible){
        const walker=document.createTreeWalker(answer.el,NodeFilter.SHOW_TEXT);
        for(let node=walker.nextNode();node;node=walker.nextNode()){
            if(isStoppedLabel(node.textContent)&&node.parentElement&&isStoppedStatus(node.parentElement)){
                stoppedThinkingVisible=true;break;
            }
        }
    }
}
const pageText=String(document.body?.innerText||'').slice(-12000);
let error=null;
// A stream can fail after real Codex tool receipts without producing an assistant
// answer. ChatGPT renders that failure as an alert inside the current turn, not
// inside answer.el; otherwise the gateway waits for the full generation deadline.
const currentTurn=(newUser?.el||answer?.el)?.closest('[data-content-search-turn-key],[data-turn-key],[data-turn-id],[data-testid^="conversation-turn-"]')||null;
const streamErrorAlert=[...document.querySelectorAll('[role="alert"]')].find(candidate=>{
    if(steeringResponse&&(!steeringUser||(!connectorSteeringUser&&!afterSteeringUser(steeringUser,candidate))))return false;
    const label=String(candidate.innerText||candidate.textContent||'').replace(/\s+/g,' ').trim();
    if(!/^(?:消息流中的错误|訊息串流發生錯誤|Error in message stream|Error in the message stream)(?:\s|$)/i.test(label)
        ||!visible(candidate))return false;
    // Quoted errors, embedded alerts and a user's bubble remain transcript content.
    // Only native chrome outside those roots can invalidate this owned page stream.
    if(candidate.closest('.markdown,[data-markdown-text-style],pre,code,blockquote,[data-user-message-bubble],[data-message-author-role="user"],[data-conversation-role="user"],[data-content-search-unit-key$=":user"]'))return false;
    if(currentTurn)return currentTurn.contains(candidate);
    return newUser?after(newUser.el,candidate):false;
});
const steeringCutoff=steeringResponse&&!connectorSteeringUser?steeringUser:null;
const conversationReplacement=conversationReplacementCard(newUser,answer,steeringCutoff);
if(conversationReplacement&&!answer&&newUser&&(newUser===lastUser||newUser===steeringUser)&&strong(newUser.id)
    &&answerCandidates.length===0&&sameGroupAnswers.length===0){
    conversationReplacement.descriptor.current_user_without_answer=true;
}
const networkCard=conversationReplacement?null:networkErrorCard(newUser,answer,__REGULAR_RECOVERY__,steeringCutoff);
const networkRetry=networkCard?.descriptor||null;
if(networkRetry&&steeringCutoff)networkRetry.steering_marker=expectedSteeringMarker;
if(conversationReplacement)error={code:'CHATGPT_CONVERSATION_EXHAUSTED',message:'This ChatGPT conversation has reached its terminal capacity and must continue in a new chat.'};
else if(networkCard)error={code:'CHATGPT_NETWORK_ERROR',message:'ChatGPT 当前回答出现网络错误，页面提供重试。'};
else if(stoppedThinkingVisible)error={code:'CHATGPT_STOPPED_THINKING',message:'ChatGPT 已停止思考，当前回答不能确认为完成。'};
else if(/your session has expired|你的工作階段已過期|您的工作階段已過期|你的会话已过期|您的会话已过期/i.test(pageText))error={code:'CHATGPT_SESSION_EXPIRED',message:'ChatGPT 网页会话已过期。'};
else if(streamErrorAlert)error={code:'CHATGPT_MESSAGE_STREAM_ERROR',message:'ChatGPT 当前回答的消息流已断开，页面提供重试；原页面不能继续确认本回合。'};
else if(answer&&answerNodes(answer.el,'[data-testid="regenerate-thread-error-button"]').length&&/你提交的消息过长|你提交的訊息過長|the message you submitted was too long|message is too long|input is too long/i.test(visibleText))error={code:'CHATGPT_MESSAGE_TOO_LARGE',message:'ChatGPT 拒绝了当前消息：消息过长。请压缩上下文后继续。'};
else if((answer&&answerNodes(answer.el,'[data-testid="regenerate-thread-error-button"]').length)||(!steeringResponse&&/something went wrong[\s\S]{0,300}help\.openai\.com/i.test(pageText)))error={code:'CHATGPT_UPSTREAM_ERROR',message:'ChatGPT 页面显示生成错误。'};
const recoveryAnchor=__REGULAR_RECOVERY__?{document_id:String(globalThis.performance?.timeOrigin??''),
    user_id:users.at(-1)?.id||null,assistant_id:assistants.at(-1)?.id||null}:null;
return {url:String(location.href||''),temporary_chat:temporaryChatPage(location.pathname,location.search),new_user:!!newUser,new_user_id:newUser?.id||null,initial_binding_witness:initialBindingWitness,continuation_user_accepted:!!continuationUser,steering_user_accepted:!!steeringUser,steering_connector_group:steeringResponse&&!!connectorSteeringUser,response_present:responsePresent,response_id:answer?.id||null,generation_running:running,send_button_visible:sendButtonVisible,recovery_idle_button_visible:recoveryIdleButtonVisible,send_button_disabled:sendButtonVisible?!!endSend[0].disabled:null,completion_action_visible:completion,stopped_thinking_visible:stoppedThinkingVisible,transport_recovery_visible:transportRecoveryVisible,conversation_replacement:conversationReplacement?.descriptor||null,network_retry:networkRetry,content_present:contentPresent,markdown,markdown_segments:markdownSegments,metric_card_legacy:metricCardLegacy,visible_text:visibleText,response_html:responseHtml,artifact_candidates:artifactCandidates,commentary_blocks:commentaryBlocks,answer_root_count:answerRootCount,commentary_root_count:commentaryRootCount,baseline_user_count:beforeUserCount,baseline_assistant_count:beforeAssistantCount,user_count:users.length,assistant_count:assistants.length,identity_new_user_count:identityUsers.length,identity_new_assistant_count:identityAssistants.length,answer_candidate_count:answerCandidates.length,stop_confirmation_pending:generationStopConfirmation().present,recovery_anchor:recoveryAnchor,error};
JS;
        return self::wrap(str_replace(
            ['__USERS__', '__ASSISTANTS__', '__USER_COUNT__', '__ASSISTANT_COUNT__', '__MARKER__', '__BOUND__',
                '__INITIAL_BINDING__', '__REGULAR_RECOVERY__', '__TEMPORARY_SUBMISSION__', '__ACCEPTED_TEMPORARY_SUBMISSION__', '__RECOVERY_IDLE__', '__STEERING_MARKER__', '__STEERING_CONNECTOR_STARTED__'],
            [$users, $assistants, (string) $userCount, (string) $assistantCount, $marker, $bound,
                $initialBinding, $regularRecovery ? 'true' : 'false', $temporary, $acceptedTemporarySubmission ? 'true' : 'false',
                $regularRecovery || $compactionSourceIdle ? 'true' : 'false', $steering, $steeringConnectorStarted ? 'true' : 'false'],
            $body
        ), $legacyCitations);
    }

    /**
     * Activate only the exact native network-error control already observed for this response.
     * The caller must first reserve its durable retry intent; this recheck rejects a changed,
     * hidden, ambiguous, disabled or already-running page without submitting composer text.
     * @param array $expected Snapshot network_retry descriptor plus its 64-hex attempt_key.
     * @return string CDP expression returning clicked/code; a document-local latch also fences
     * duplicate evaluation of the same durable intent when its acknowledgement is lost.
     */
    public static function clickNetworkRetryExpression(array $expected): string
    {
        $expectedJson = json_encode($expected, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        return self::wrap(str_replace('__EXPECTED__', $expectedJson, <<<'JS'
const expected=__EXPECTED__;
if(!/^[a-f0-9]{64}$/.test(String(expected.attempt_key||'')))return {clicked:false,code:'invalid_intent'};
if(generationStop())return {clicked:false,code:'generation_running'};
const users=userTurns().map((el,i)=>({el,id:turnId(el,i,'user')}));
const assistants=assistantTurns().map((el,i)=>({el,id:turnId(el,i,'assistant')}));
const steeringUser=expected.steering_marker?markedSteeringUser(expected.steering_marker):null;
if(expected.steering_marker&&steeringUser?.id!==expected.user_id)return {clicked:false,code:'response_changed'};
const user=steeringUser||(expected.user_id?users.find(entry=>entry.id===expected.user_id):null);
const answer=expected.response_id?(assistants.find(entry=>entry.id===expected.response_id)
    ||retainedInitialAssistant(assistants,new Set(),expected.response_id)):null;
if((expected.user_id&&!user)||(expected.response_id&&!answer))return {clicked:false,code:'response_changed'};
if((user&&!steeringUser&&users.at(-1)?.id!==user.id)||(answer&&assistants.at(-1)?.el!==answer.el))return {clicked:false,code:'response_changed'};
const card=networkErrorCard(user,answer,expected.allow_message_stream===true,steeringUser);
if(!card||card.descriptor.fingerprint!==expected.fingerprint
    ||card.descriptor.failure_id!==expected.failure_id)return {clicked:false,code:'error_changed'};
if(!card.descriptor.available)return {clicked:false,code:'retry_unavailable'};
const key=Symbol.for('rcmaker.network.retry.intents');
const intents=window[key]||(window[key]=new Set());
if(intents.has(expected.attempt_key))return {clicked:false,code:'already_attempted'};
intents.add(expected.attempt_key);
card.button.click();
return {clicked:true,code:null};
JS));
    }

    /**
     * Focus one exact artifact anchor or named download control in the current assistant answer.
     * Baseline turn IDs exclude historical answers; ambiguous matches fail without activating UI.
     * Group promotion uses the same exact inner-anchor proof as response observation.
     * @param list<string> $baselineUserIds
     * @param list<string> $baselineAssistantIds
     * @param string $href Observed URL, or empty for a file card without a public href.
     * @param string $filename Exact observed artifact name.
     * @param string $boundResponseId Stable assistant identity bound to the submitted message.
     * @param string $temporarySubmission Physical Temporary Chat response identity, if present.
     * @param string $initialBindingMarker Physical first saved-chat submission identity, if present.
     * @param string $steeringMarker Exact native user update in a grouped reply, if present.
     * @return string CDP expression returning ok/code/count/kind; activation uses native keyboard input.
     */
    public static function focusArtifactDownloadExpression(array $baselineUserIds, array $baselineAssistantIds,
        string $href, string $filename, string $boundResponseId = '', string $temporarySubmission = '',
        string $initialBindingMarker = '', string $steeringMarker = ''): string
    {
        $users = json_encode(array_values($baselineUserIds), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $assistants = json_encode(array_values($baselineAssistantIds), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $expectedHref = json_encode($href, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $expectedFilename = json_encode($filename, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $bound = json_encode($boundResponseId, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $temporary = json_encode($temporarySubmission, JSON_THROW_ON_ERROR);
        $initialBinding = json_encode($initialBindingMarker, JSON_THROW_ON_ERROR);
        $steering = json_encode($steeringMarker, JSON_THROW_ON_ERROR);
        return self::wrap(str_replace(
            ['__USERS__', '__ASSISTANTS__', '__HREF__', '__FILENAME__', '__BOUND__', '__TEMPORARY_SUBMISSION__', '__INITIAL_BINDING__', '__STEERING_MARKER__'],
            [$users, $assistants, $expectedHref, $expectedFilename, $bound, $temporary, $initialBinding, $steering],
            <<<'JS'
const beforeUsers=new Set(__USERS__);const beforeAssistants=new Set(__ASSISTANTS__);const expectedHref=__HREF__,expectedFilename=__FILENAME__,boundResponseId=__BOUND__;
const users=userTurns().map((el,i)=>({el,id:turnId(el,i,'user')}));
const assistants=assistantTurns().map((el,i)=>({el,id:turnId(el,i,'assistant')}));
const strong=id=>typeof id==='string'&&id!==''&&id!=='group:assistant:'&&id!=='group:user:'
    &&!/^conversation-turn-\d+$/.test(id)&&!/^turn-\d+$/.test(id);
const identityUsers=users.filter(entry=>strong(entry.id)&&!beforeUsers.has(entry.id));
const after=(left,right)=>Boolean(left&&right&&(left.compareDocumentPosition(right)&Node.DOCUMENT_POSITION_FOLLOWING));
const identityAssistants=assistants.filter(entry=>strong(entry.id)&&!beforeAssistants.has(entry.id));
const lastUser=users.at(-1)||null;
const countGrowthUser=users.length>beforeUsers.size&&lastUser&&!beforeUsers.has(lastUser.id)?lastUser:null;
const uniqueUser=identityUsers.length===1?identityUsers[0]:null;
const baselineAssistant=assistants.filter(entry=>beforeAssistants.has(entry.id)).at(-1)||null;
const baselineVisible=users.some(entry=>beforeUsers.has(entry.id))||!!baselineAssistant;
const reorderedAgent=uniqueUser&&identityAssistants.length===1
    &&identityAssistants[0].el.closest('[data-content-search-turn-key]')?.querySelector('[data-chatgpt-agent-turn-start]')
    &&after(identityAssistants[0].el,uniqueUser.el);
const identityUser=uniqueUser&&((baselineVisible&&(!baselineAssistant||after(baselineAssistant.el,uniqueUser.el)))||reorderedAgent)
    ?uniqueUser:null;
const newUser=countGrowthUser||identityUser;
const boundMatches=boundResponseId?assistants.filter(entry=>entry.id===boundResponseId):[];
const answerCandidates=newUser?assistants.filter(entry=>after(newUser.el,entry.el)&&!beforeAssistants.has(entry.id)):[];
const sameGroupResponseId=newUser?.id.startsWith('group:user:')
    ?'group:assistant:'+newUser.id.slice('group:user:'.length):null;
const sameGroupAnswers=sameGroupResponseId?assistants.filter(entry=>entry.id===sameGroupResponseId&&!beforeAssistants.has(entry.id)):[];
const temporarySubmission=__TEMPORARY_SUBMISSION__;
const initialTemporary=temporarySubmission&&beforeUsers.size===0&&beforeAssistants.size===0&&users.length===1
    &&assistants.length===1&&sameGroupAnswers.length===1&&sameGroupAnswers[0].el===newUser?.el
    &&temporaryChatPage(location.pathname,location.search);
const initialBindingMarker=__INITIAL_BINDING__;
const initialRegular=initialBindingMarker&&beforeUsers.size===0&&beforeAssistants.size===0&&users.length===1
    &&assistants.length===1&&sameGroupAnswers.length===1&&sameGroupAnswers[0].el===newUser?.el
    &&!temporaryChatPage(location.pathname,location.search);
const promoted=boundMatches.length===0
    ?promotedAssistant(assistants,beforeAssistants,boundResponseId,sameGroupResponseId)
        ||(initialTemporary&&boundResponseId?observeNativeInitialGroup(temporarySubmission,boundResponseId,sameGroupAnswers[0]):null)
        ||(initialRegular&&boundResponseId?observeNativeInitialGroup(initialBindingMarker,boundResponseId,sameGroupAnswers[0],false,true):null):null;
const answer=boundResponseId?(boundMatches.length===1?boundMatches[0]:promoted)
    :sameGroupResponseId?(sameGroupAnswers.length===1?sameGroupAnswers[0]:null)
    :answerCandidates.length===1?answerCandidates[0]
        :(!newUser&&users.length===0&&identityAssistants.length===1?identityAssistants[0]:null);
if(!answer)return {ok:false,code:'CHATGPT_ARTIFACT_RESPONSE_MISSING',count:0};
const steeringUser=__STEERING_MARKER__?markedSteeringUser(__STEERING_MARKER__):null;
if(__STEERING_MARKER__&&(!steeringUser||!afterSteeringUser(steeringUser,answer.el)&&!answer.el.contains(steeringUser.el)))
    return {ok:false,code:'CHATGPT_ARTIFACT_RESPONSE_MISSING',count:0};
const scopedNodes=selector=>[...answer.el.querySelectorAll(selector)].filter(node=>!steeringUser||afterSteeringUser(steeringUser,node));
const allMarkdown=scopedNodes('.markdown,[data-markdown-text-style]')
    .filter(candidate=>{
        if(!answer.el.hasAttribute('data-turn-key'))return true;
        const unit=candidate.closest('[data-content-search-unit-key]');
        return unit?(unit.matches('[data-content-search-unit-key$=":assistant"]')
            ||[...unit.children].some(child=>child.getAttribute('data-conversation-role')==='assistant'))
            :candidate.closest('[data-conversation-role="assistant"]')!==null
                ||ownedAssistantMessageRoot(candidate,answer.el,true);
    });
const statuses=scopedNodes('[data-streaming-response-status]');
const firstStatus=statuses[0]||null;
const commentary=allMarkdown.filter(candidate=>candidate.closest('[data-streaming-response-status]')!==null
    ||candidate.closest('[data-testid^="cot-v5"]')!==null
    ||candidate.closest('.loading-shimmer')!==null
    ||candidate.closest('.aria-busy')!==null
    ||(firstStatus!==null&&Boolean(candidate.compareDocumentPosition(firstStatus)&Node.DOCUMENT_POSITION_FOLLOWING)));
let roots=allMarkdown.filter(candidate=>!commentary.includes(candidate));
if(allMarkdown.length===0){
    const fallback=scopedNodes('[data-message-author-role="assistant"],[data-conversation-role="assistant"]')[0]
        ||(answer.el.hasAttribute('data-turn-key')?null:answer.el);
    if(fallback)roots=[fallback];
}
const candidates=[];
for(const anchor of roots.flatMap(root=>[...root.querySelectorAll('a')]).filter(visible)){
    const raw=String(anchor.getAttribute('href')||'').trim();const download=String(anchor.getAttribute('download')||'').trim();
    if(!artifactAnchor(anchor)||raw==='')continue;
    let normalized=raw;let base='';
    try{const url=new URL(raw,location.href);normalized=url.href;base=decodeURIComponent(url.pathname.split('/').filter(Boolean).at(-1)||'');}catch(_error){try{base=decodeURIComponent(raw.split(/[?#]/)[0].split('/').filter(Boolean).at(-1)||'');}catch(_ignored){}}
    const label=String(anchor.innerText||anchor.textContent||'').replace(/\s+/g,' ').trim();
    let suggested=download||((base.includes('.')&&base.length<=180)?base:'')||((label&&label.length<=180)?label:'')||base||'artifact';
    suggested=suggested.replace(/[\r\n\t]/g,' ').trim().slice(0,180)||'artifact';
    if(normalized===expectedHref&&suggested===expectedFilename)candidates.push(anchor);
}
if(candidates.length>1)return {ok:false,code:'CHATGPT_ARTIFACT_LINK_AMBIGUOUS',count:candidates.length};
let target=candidates[0]||null;let kind=target?'anchor':null;
if(!target){
    const rowTargets=[];
    for(const row of scopedNodes('*').filter(node=>String(node.className||'').split(/\s+/).includes('group/artifact-row'))){
        const buttons=[...row.querySelectorAll('button')].filter(visible);
        const openers=buttons.filter(button=>String(button.className||'').split(/\s+/).includes('group/open-file')&&String(button.getAttribute('aria-label')||'').trim()===expectedFilename);
        if(openers.length!==1)continue;
        const actions=buttons.filter(button=>button!==openers[0]&&/^(?:download(?: file)?|下载(?:文件)?|下載(?:檔案|文件)?)$/i.test(String(button.getAttribute('aria-label')||'').trim()));
        if(actions.length===1)rowTargets.push(actions[0]);
    }
    if(rowTargets.length===1){target=rowTargets[0];kind='artifact_row_download';}
    else if(rowTargets.length>1)return {ok:false,code:'CHATGPT_ARTIFACT_LINK_AMBIGUOUS',count:rowTargets.length};
}
if(!target){
    const cards=roots.flatMap(root=>[...root.querySelectorAll('button')]).filter(button=>visible(button)&&button.querySelector('[data-testid="library-file-icon"]'))
        .filter(button=>{const aria=String(button.getAttribute('aria-label')||'').replace(/\s+/g,' ').trim();const label=String(button.innerText||button.textContent||'').replace(/\s+/g,' ').trim();return aria===expectedFilename||label===expectedFilename||aria.endsWith(expectedFilename)||label.endsWith(expectedFilename);});
    if(cards.length!==1)return {ok:false,code:cards.length>1?'CHATGPT_ARTIFACT_LINK_AMBIGUOUS':'CHATGPT_ARTIFACT_LINK_MISSING',count:cards.length};
    target=cards[0];kind='inline_file_card';
}
target.focus();
return {ok:document.activeElement===target,code:document.activeElement===target?null:'CHATGPT_ARTIFACT_LINK_FOCUS_FAILED',count:1,kind};
JS
        ));
    }

    /** Compose shared DOM readers and optionally fence model preparation to an idle document. */
    private static function wrap(string $body, bool $legacyCitations = false, ?array $idleModelDocument = null): string
    {
        $composer = json_encode(self::COMPOSER, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $user = json_encode(self::USER, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $assistant = json_encode(self::ASSISTANT, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $effortControl = json_encode(self::EFFORT_CONTROL, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $documentGuard = '';
        if ($idleModelDocument !== null) {
            $documentGuard = 'const expectedDocument=' . json_encode($idleModelDocument, JSON_THROW_ON_ERROR) . ';' . <<<'JS'
if(String(location.href)!==expectedDocument.url||String(performance.timeOrigin)!==expectedDocument.document_id)
    return {ok:false,code:'CHATGPT_MODEL_DOCUMENT_CHANGED'};
if(generationStop()||generationStopConfirmation().present)
    return {ok:false,generation_running:true,code:'CHATGPT_MODEL_CONTROL_BUSY'};
JS;
        }
        return '(function(){const COMPOSER=' . $composer . ',USER=' . $user . ',ASSISTANT=' . $assistant . ',MODEL_CONTROL=' . $effortControl . ';'
            . 'const legacyCitations=' . ($legacyCitations ? 'true' : 'false') . ';'
            . <<<'JS'
const visible=el=>{if(!el)return false;const s=getComputedStyle(el),r=el.getBoundingClientRect();return s.display!=='none'&&s.visibility!=='hidden'&&Number(s.opacity||1)!==0&&r.width>0&&r.height>0};
const visibleOne=selector=>[...document.querySelectorAll(selector)].find(visible)||null;
// DIL phase prose can sit outside role/search-unit wrappers within the bound assistant turn.
// Require matching native renderer references; user/code and nested foreign groups never qualify.
// Only first-send remount recovery may substitute a unique search reference before selection hydrates.
const ownedAssistantMessageRoot=(root,owner,requireRendered=false,allowSearchReference=false)=>{
    if(root.getAttribute('data-markdown-text-style')!=='assistant-message'
        ||root.closest('[data-user-message-bubble],[data-message-author-role="user"],[data-conversation-role="user"],[data-content-search-unit-key$=":user"],pre,code'))return false;
    const group=root.closest('[data-turn-key]');
    if(group&&group!==owner)return false;
    const selection=root.closest(allowSearchReference
        ?'[data-chatgpt-selection-message-id],[data-chatgpt-selection-conversation-id]'
        :'[data-chatgpt-selection-message-id]');
    if(!selection||!owner.contains(selection))return false;
    // Response extraction retains hidden root identities so it cannot fall back to a whole
    // transcript when all prose is collapsed; its existing visibility filters exclude their text.
    // Download focus additionally requires a rendered root before authorizing an interaction.
    if(requireRendered)for(let node=root;node&&owner.contains(node);node=node.parentElement){
        const style=getComputedStyle(node);
        if(node.hasAttribute('hidden')||node.hasAttribute('inert')||node.getAttribute('aria-hidden')==='true'
            ||style.display==='none'||style.visibility==='hidden'||Number(style.opacity||1)===0)return false;
    }
    const id=assistantMessageReference(selection,owner,allowSearchReference);
    if(!id)return false;
    return [...root.querySelectorAll('[data-dil-message-id]')].some(message=>
        message.getAttribute('data-dil-message-id')===id
        &&message.closest(allowSearchReference
            ?'[data-chatgpt-selection-message-id],[data-chatgpt-selection-conversation-id]'
            :'[data-chatgpt-selection-message-id]')===selection
        &&message.closest('[data-dil-source-message-id]')?.getAttribute('data-dil-source-message-id')===id);
};
// Duplicate tokens in the native search wrapper are normal. Conflicting IDs, quoted
// wrappers and explicitly present but invalid selection IDs never get a fallback.
const assistantMessageReference=(selection,owner,allowSearchReference)=>{
    if(selection.hasAttribute('data-chatgpt-selection-message-id'))
        return String(selection.getAttribute('data-chatgpt-selection-message-id')||'');
    if(!allowSearchReference)return '';
    const search=selection.closest('[data-chatgpt-search-message-ids]');
    if(!search||!owner.contains(search)||search.closest('.markdown,[data-markdown-text-style],pre,code,blockquote'))return '';
    const ids=[...new Set(String(search.getAttribute('data-chatgpt-search-message-ids')||'').split(/\s+/).filter(Boolean))];
    return ids.length===1?ids[0]:'';
};
// Model controls can remain laid out while their advanced panel is inert. Keep
// this stricter check local to model selection; streaming extraction is unchanged.
const modelRendered=el=>{
    if(!visible(el))return false;
    for(let node=el;node;node=node.parentElement){
        if(node.matches('[hidden],[inert],[aria-hidden="true"],[role="menu"][data-state="closed"],[data-testid="composer-intelligence-picker-content"][data-state="closed"]'))return false;
        const style=getComputedStyle(node);
        if(style.display==='none'||style.visibility==='hidden'||Number(style.opacity||1)===0)return false;
    }
    return true;
};
// Accessible family captions belong to this picker, not its tooltip or conversation.
const modelFamilyLabel=el=>{
    const norm=text=>String(text||'').replace(/\s+/g,' ').trim();
    const accessible=norm(el.getAttribute('aria-label'));
    if(accessible&&modelFamilyKey(accessible)!==null)return accessible;
    const full=norm(el.textContent);
    if(modelFamilyKey(full)!==null)return full;
    // Retirement/availability badges are separate descendants of the radio's title.
    // Take an actual title node, rather than stripping guessed dates or warning languages.
    const titles=[];
    const visit=node=>{
        if(node.nodeType===Node.TEXT_NODE){const text=norm(node.nodeValue||node.textContent);if(modelFamilyKey(text)!==null)titles.push(text);return;}
        if(node.nodeType!==Node.ELEMENT_NODE)return;
        const text=norm(node.textContent);
        if(modelFamilyKey(text)!==null){titles.push(text);return;}
        for(const child of node.childNodes)visit(child);
    };
    for(const child of el.childNodes)visit(child);
    return [...new Set(titles)].length===1?titles[0]:(accessible||full);
};
const modelFamilyKey=label=>{
    if(/^(?:Latest|最新)$/i.test(label))return 'latest';
    // GPT-6's website family radio may show only "6". Preserve its exact caption.
    const parts=/^(?:GPT[-\s]?)?(\d+(?:\.\d+)?)(?:\s+([A-Za-z]+(?:\s+[A-Za-z]+)*))?$/i.exec(label);
    if(!parts)return null;
    const suffix=String(parts[2]||'').toLowerCase();
    if(/\b(?:pro|instant|medium|high|leaving|retiring|deprecated)\b/i.test(suffix))return null;
    return 'gpt-'+parts[1]+(suffix?'-'+suffix.replace(/ /g,'-'):'');
};
// During rollout the same physical slider can carry both old and new wrappers.
// Deduplicate only that DOM identity, preserving ambiguity for separate sliders.
const modelEffortContainers=selector=>{
    const candidates=[...document.querySelectorAll(selector)].filter(modelRendered);
    return candidates.filter(outer=>!candidates.some(inner=>{
        if(outer===inner||!outer.contains(inner))return false;
        const a=outer.querySelectorAll('[role="slider"]'),b=inner.querySelectorAll('[role="slider"]');
        return a.length===1&&b.length===1&&a[0]===b[0];
    }));
};
// Focus and readback must resolve the same keyboard owner after a wrapper remount.
const modelEffortSliderOwner=container=>container.querySelector('[role="slider"]')?.closest('[role="menuitem"]')||container.closest('[role="menuitem"]')||container;
const modelPickerMenu=()=>{
    const composer=visibleOne(COMPOSER),form=composer?.closest('form');
    const controls=[...(form?.querySelectorAll(MODEL_CONTROL)||[])].filter(modelRendered);
    if(controls.length!==1)return null;
    const owned=document.getElementById(controls[0].getAttribute('aria-controls')||'');
    if(owned&&modelRendered(owned)&&owned.matches('[role="menu"],[role="group"],[data-testid="composer-intelligence-picker-content"]'))return owned;
    const marker='[data-model-picker-view],[data-model-reasoning-effort-slider],[data-model-picker-power-slider],[data-reasoning-slider]';
    const menus=[...document.querySelectorAll('[role="menu"],[data-testid="composer-intelligence-picker-content"],[role="group"]')]
        .filter(el=>modelRendered(el)&&el.querySelector(marker));
    const innermost=menus.filter(el=>!menus.some(other=>other!==el&&el.contains(other)));
    return innermost.length===1?innermost[0]:null;
};
const generationStop=()=>{
    const legacy=visibleOne('[data-testid="stop-button"]');if(legacy)return legacy;
    const composer=visibleOne(COMPOSER),form=composer?.closest('form');if(!form)return null;
    return [...form.querySelectorAll('button[aria-label]')].filter(visible).find(button=>
        /^(?:Stop|Stop generating|停止|停止生成)$/.test(String(button.getAttribute('aria-label')||'').trim()))||null;
};
// This is native Stop confirmation chrome, never a tool permission or message-body button.
// A visible unrecognized/ambiguous modal blocks Stop as well as idle acknowledgement.
const generationStopConfirmation=()=>{
    const dialogs=[...document.querySelectorAll('[role="dialog"],[role="alertdialog"],dialog[open]')]
        .filter(el=>{
            if(!modelRendered(el)||el.closest(USER+','+ASSISTANT+',pre,code'))return false;
            // The native floating backend panel is a nonmodal dialog, not Stop confirmation.
            if(el.matches('[aria-modal="false"][data-quick-chat-drag-handle="true"][data-pip-obstacle="quick-chat"]'))return false;
            // Radix popovers also use role=dialog. Ignore only an exact popover
            // with one usable editor outside it and no modal lock on that editor.
            if(!el.matches('div[role="dialog"][data-slot="popover-content"][data-state="open"]:not([aria-modal="true" i])')
                ||!el.parentElement?.hasAttribute('data-radix-popper-content-wrapper')
                ||document.body?.hasAttribute('data-scroll-locked')||el.querySelector('[data-testid="stop-button"]'))return true;
            const editors=[...document.querySelectorAll(COMPOSER)].filter(modelRendered);
            return editors.length!==1||el.contains(editors[0])||getComputedStyle(editors[0]).pointerEvents==='none';
        });
    if(dialogs.length!==1)return {present:dialogs.length>0,button:null};
    const dialog=dialogs[0],norm=value=>String(value||'').replace(/\s+/g,' ').trim();
    const titles=[norm(dialog.getAttribute('aria-label'))];
    const labelled=norm(dialog.getAttribute('aria-labelledby')).split(' ').filter(Boolean)
        .map(id=>document.getElementById(id)).filter(el=>el&&dialog.contains(el));
    if(labelled.length)titles.push(norm(labelled.map(el=>el.textContent).join(' ')));
    for(const heading of dialog.querySelectorAll('h1,h2,h3,[role="heading"]'))titles.push(norm(heading.textContent));
    const title=/^(?:要停止生成这条回复吗[？?]?|停止生成这条回复[？?]|Stop generating this response[?]?|Stop generating[?])$/i;
    if(!titles.some(text=>title.test(text)))return {present:true,button:null};
    const buttons=[...dialog.querySelectorAll('button')].filter(modelRendered);
    const label=el=>norm(el.getAttribute('aria-label')||el.innerText||el.textContent);
    const stops=buttons.filter(el=>/^(?:停止|停止生成|Stop|Stop generating)$/i.test(label(el)));
    const keep=buttons.filter(el=>/^(?:继续思考|继续生成|Keep thinking|Continue thinking|Keep generating|Continue generating)$/i.test(label(el)));
    const button=stops.length===1&&keep.length===1&&!stops[0].disabled
        &&stops[0].getAttribute('aria-disabled')!=='true'?stops[0]:null;
    return {present:true,button};
};
// Confirm at most once per physical button and stop scope. An uncertain CDP response
// reads back the same dialog; it must not toggle Stop again or approve unrelated UI.
const actOnGenerationStop=(click,confirm,scope)=>{
    const dialog=generationStopConfirmation(),stop=generationStop();
    if(dialog.present){
        let clicked=false;
        if(confirm&&dialog.button){
            const key=Symbol.for('rcmaker.stop.confirmation');
            if(dialog.button[key]!==scope){dialog.button[key]=scope;dialog.button.click();clicked=true;}
        }
        return {running:true,stopped:false,confirmation_pending:true,confirmation_clicked:clicked};
    }
    if(stop&&click)stop.click();
    return {running:!!stop,stopped:!!stop&&click,confirmation_pending:false,confirmation_clicked:false};
};
const temporaryChatPage=(path,search)=>{
    const flags=new URLSearchParams(search||'').getAll('temporary-chat');
    return flags.length===1&&flags[0]==='true'
        &&(path==='/'||/^\/c\/(?:local-chatgpt%3a)?[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/i.test(path));
};
// A first native answer can change from one UUID group to another while the
// renderer keeps the native local conversation. Keep the witness in this document
// only. A new conversation, submission, or different user bubble cannot borrow it.
// Saved chats also require the observed initial source, pinned route and exact
// binding marker in the sole user bubble; temporary acceptance keeps its own gate.
const observeNativeInitialGroup=(source,bound,entry,acceptedSubmission=false,savedChat=false)=>{
    const uuid=/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/i;
    const group=entry?.el;
    const id=group?.getAttribute('data-turn-key')||'';
    if(!uuid.test(id)||entry.id!=='group:assistant:'+id)return null;
    const container=group.closest('[data-chatgpt-conversation-selection-target]');
    const conversation=container?.getAttribute('data-chatgpt-conversation-selection-target')||'';
    if(!conversation.startsWith('local-chatgpt:')||!uuid.test(conversation.slice('local-chatgpt:'.length)))return null;
    const bubbles=[...group.querySelectorAll('[data-user-message-bubble]')].filter(node=>
        node.closest('[data-turn-key]')===group&&!node.closest('[data-content-search-unit-key$=":assistant"],[data-markdown-text-style="assistant-message"],blockquote,pre'));
    // ChatGPT can truncate a long user bubble on remount. Compare its bounded,
    // unchanged start within the exact native conversation and physical submission.
    const text=bubbles.length===1?bubbles[0].textContent.slice(0,2048):'';
    if(!text)return null;
    const key=Symbol.for(savedChat?'rcmaker.regular.initial.group':'rcmaker.temporary.initial.group');
    const prior=globalThis[key],path=location.pathname;
    const sameSource=prior?.source===source;
    let initial=null;
    if(savedChat){
        initial=globalThis[Symbol.for('rcmaker.initial.response')];
        const marker='<rcmaker_chat_binding>'+source+'</rcmaker_chat_binding>',markerAt=text.indexOf(marker);
        if(initial?.source!==source||temporaryChatPage(path,location.search)||markerAt<0||markerAt>256
            ||(bound&&initial.assistant!==bound&&(!sameSource||prior.bound!==bound))
            ||(sameSource&&prior.conversation!==conversation))return null;
        let sameRoute=false;
        try{
            const from=new URL(initial.url),to=new URL(location.href);
            const localPath='/c/'+encodeURIComponent(conversation).toLowerCase();
            sameRoute=initialResponseUrlMatches(initial.url,String(location.href))
                ||(from.origin===to.origin&&!from.searchParams.has('temporary-chat')
                    &&from.pathname.toLowerCase()===localPath&&uuid.test(to.pathname.slice(3)));
        }catch(_){return null;}
        if(!sameRoute)return null;
        acceptedSubmission=true;
    }
    const sameWitness=sameSource&&prior.bound===(bound||entry.id)
        &&prior.conversation===conversation&&prior.text===text;
    const reattach=()=>{
        if(initial){initial.url=String(location.href);initial.assistant=entry.id;}
        return {...entry,id:bound};
    };
    if(bound&&bound!==entry.id&&!sameWitness){
        // The optimistic group may bind before its native conversation wrapper exists.
        // Recover from the accepted submission itself, using the exact marker in the
        // sole native user bubble. Assistant-authored text cannot supply this witness.
        const marker='<rcmaker_chat_binding>'+source+'</rcmaker_chat_binding>';
        const markerAt=text.indexOf(marker);
        if(!acceptedSubmission||!uuid.test(path.slice(3))||!bound.startsWith('group:assistant:')
            ||!uuid.test(bound.slice('group:assistant:'.length))||markerAt<0||markerAt>256
            ||(sameSource&&uuid.test(prior.path.slice(3))&&prior.path!==path))return null;
        globalThis[key]={source,bound,path,conversation,text};
        return reattach();
    }
    if(!sameSource){
        if(!bound||bound===entry.id)globalThis[key]={source,bound:entry.id,path,conversation,text};
        return null;
    }
    if(!sameWitness)return null;
    const localPath='/c/'+encodeURIComponent(conversation).toLowerCase();
    const localToStable=prior.path.toLowerCase()===localPath&&uuid.test(path.slice(3));
    const rootToChat=prior.path==='/'&&(path.toLowerCase()===localPath||uuid.test(path.slice(3)));
    if(prior.path!==path&&!localToStable&&!rootToChat)return null;
    // Once the route is stable, prevent a later same-document move to another UUID.
    if(uuid.test(path.slice(3)))prior.path=path;
    return bound&&bound!==entry.id?reattach():null;
};
const composerSendButtons=editor=>{
    const form=editor.closest('form');
    if(!form)return [];
    const legacy=[...form.querySelectorAll('[data-testid="send-button"]')].filter(visible);
    if(legacy.length)return legacy;
    return [...form.querySelectorAll('button[type="submit"]')].filter(visible);
};
// The account plan is read only from a plan badge inside the profile-menu button.
// New ChatGPT renders this button by accessible name and uses a text-xs badge;
// older builds use accounts-profile-button and text-caption-regular. Never infer
// a plan from a person's name, an upgrade offer, or conversation content.
// Collapsing the sidebar leaves its hydrated profile and badge in the DOM while
// the visible avatar has no badge. Visibility is therefore not account evidence.
// Ignore disabled loading placeholders; conflicting hydrated badges stay unknown.
const accountPlan=()=>{
    const profiles=document.querySelectorAll('[data-testid="accounts-profile-button"],button[aria-label="打开个人资料菜单"],button[aria-label="Open profile menu"],button[aria-label="Open account menu"]');
    const names={'free':'free','免费':'free','免费版':'free','go':'go','plus':'plus','pro':'pro','business':'business','team':'team','enterprise':'enterprise'};
    const plans=new Set();
    for(const profile of profiles){
        if(profile.disabled||profile.getAttribute('aria-disabled')==='true')continue;
        for(const badge of profile.querySelectorAll('.text-caption-regular.text-token-text-tertiary,.text-xs')){
            const plan=names[String(badge.textContent||'').trim().toLowerCase()];
            if(plan)plans.add(plan);
        }
    }
    return plans.size===1?[...plans][0]:'unknown';
};
const userTurns=()=>[...document.querySelectorAll(USER)]
    .filter(el=>el.hasAttribute('data-turn-key')||!el.closest('[data-turn-key]'));
const assistantTurns=()=>{
    const agent=[...document.querySelectorAll('[data-content-search-turn-key]')]
        .filter(el=>!el.closest('[data-turn-key]')
            &&el.querySelector('[data-chatgpt-agent-turn-start],[data-markdown-text-style="assistant-message"]'));
    const native=[...document.querySelectorAll(ASSISTANT)]
        .filter(el=>(el.hasAttribute('data-turn-key')||!el.closest('[data-turn-key]'))
            &&!agent.some(container=>container.contains(el)));
    return [...native,...agent].sort((left,right)=>left===right?0:
        (left.compareDocumentPosition(right)&Node.DOCUMENT_POSITION_FOLLOWING)?-1:1);
};
const turnId=(el,index,role)=>el.hasAttribute('data-turn-key')
    ?'group:'+role+':'+el.getAttribute('data-turn-key')
    :el.getAttribute('data-turn-id')||el.closest('[data-turn-id-container]')?.getAttribute('data-turn-id-container')
    ||el.querySelector('[data-chatgpt-selection-message-id]')?.getAttribute('data-chatgpt-selection-message-id')
    ||el.closest('[data-chatgpt-search-message-ids]')?.getAttribute('data-chatgpt-search-message-ids')?.split(/\s+/)[0]
    ||el.getAttribute('data-testid')||el.getAttribute('data-content-search-unit-key')
    ||el.getAttribute('data-content-search-turn-key')||('turn-'+index);
// An in-flight steer embeds a native user unit in the existing outer group.
// This lookup is additional to userTurns(), whose group semantics other callers use.
const markedSteeringUser=marker=>{
    const bubbleSelector='[data-user-message-bubble],[data-message-author-role="user"]';
    const entries=[...document.querySelectorAll(bubbleSelector)].filter(bubble=>visible(bubble)
        &&!bubble.parentElement?.closest(bubbleSelector+',.markdown,[data-markdown-text-style],pre,code,blockquote'));
    const matching=entries.filter(bubble=>[bubble.innerText,bubble.textContent].some(text=>String(text||'').includes(marker)));
    if(matching.length!==1||matching[0]!==entries.at(-1))return null;
    const bubble=matching[0];
    const el=bubble.closest('[data-content-search-unit-key$=":user"],[data-turn="user"]')||bubble;
    return {el,id:turnId(el,entries.length-1,'user')};
};
const afterSteeringUser=(user,node)=>node!==user.el&&!user.el.contains(node)
    &&Boolean(user.el.compareDocumentPosition(node)&Node.DOCUMENT_POSITION_FOLLOWING);
const separateSteeringUser=(users,beforeUsers,beforeAssistants,boundAnswer)=>{
    const latest=users.at(-1);
    if(!latest||!/^group:user:[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/i.test(latest.id)
        ||beforeUsers.has(latest.id)||users.filter(entry=>entry.id===latest.id).length!==1
        ||latest.el.querySelectorAll('[data-user-message-bubble]').length!==1)return null;
    const answer='group:assistant:'+latest.id.slice('group:user:'.length);
    if(beforeAssistants.has(answer))return null;
    if(boundAnswer)return boundAnswer===answer?latest:null;
    const source=users.find(entry=>entry.id===[...beforeUsers].at(-1));
    // Multiple new user groups or a remount without the actual last source
    // group leave the delivery ambiguous, even after the Connector starts.
    return source&&users.at(-2)===source
        &&!!(source.el.compareDocumentPosition(latest.el)&Node.DOCUMENT_POSITION_FOLLOWING)?latest:null;
};
// The first native response may acquire its saved UUID after being rendered at /.
// Pin that first UUID; a later SPA navigation must never move this witness to chat B.
const initialResponseUrlMatches=(from,to)=>{
    try{
        const a=new URL(from),b=new URL(to);
        const chat=/^\/c\/[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/i;
        return a.origin===b.origin&&!a.searchParams.has('temporary-chat')&&!b.searchParams.has('temporary-chat')
            &&(a.pathname==='/'||chat.test(a.pathname))&&(b.pathname==='/'||chat.test(b.pathname))
            &&(from===to||(a.pathname==='/'&&chat.test(b.pathname)));
    }catch(_){return false;}
};
// Metadata only, scoped to this JavaScript document; no message text or tool token.
// Retain the anchor through a transient bubble unmount, not through a new answer.
const observedInitialResponse=source=>{
    const saved=globalThis[Symbol.for('rcmaker.initial.response')];
    const url=String(location.href||'');
    if(!source||saved?.source!==source)return false;
    const matches=assistantTurns().map((el,i)=>({el,id:turnId(el,i,'assistant')}));
    if(matches.length!==1)return false;
    // Manual Stop may arrive before the next response poll bridges the initial remount.
    // Use that same exact native proof, never a looser URL-only transition.
    if(!initialResponseUrlMatches(saved.url,url)){
        if(!remountedInitialAssistant(matches,new Set(),saved.assistant,source,new Set(),userTurns()))return false;
    }
    // Reuse the existing native-anchor promotion check for a streaming group
    // acquiring its permanent ID; never accept an unrelated replacement answer.
    if(matches[0].id!==saved.assistant
        &&!promotedAssistant(matches,new Set(),saved.assistant,matches[0].id))return false;
    saved.url=url;saved.assistant=matches[0].id;
    return true;
};
// The first saved chat may replace its optimistic UUID group with fallback-turn-0
// while retaining its exact local conversation identity in native DIL message wrappers.
// A document-local witness from this submission bridges that one transition. Never
// infer ownership from the URL alone, text, position, or a merely unique fallback row.
const initialAssistantAnchor=(entry,conversation)=>{
    if(!entry.el.querySelector('[data-chatgpt-agent-turn-start]'))return null;
    const roots=[...entry.el.querySelectorAll('[data-markdown-text-style="assistant-message"]')];
    for(const root of roots){
        if(!ownedAssistantMessageRoot(root,entry.el,true,true))continue;
        const selection=root.closest('[data-chatgpt-selection-message-id],[data-chatgpt-selection-conversation-id]');
        if(selection.closest('.markdown,[data-markdown-text-style],pre,code,blockquote'))continue;
        if(selection.getAttribute('data-chatgpt-selection-conversation-id')===conversation)
            return assistantMessageReference(selection,entry.el,true);
    }
    return null;
};
const retainedInitialAssistant=(assistants,beforeAssistants,boundId)=>{
    const saved=globalThis[Symbol.for('rcmaker.initial.response.alias')];
    if(!saved||saved.bound!==boundId||saved.url!==String(location.href)
        ||beforeAssistants.size!==0||assistants.length!==1)return null;
    const entry=assistants[0];
    return entry.id===saved.native&&initialAssistantAnchor(entry,saved.conversation)===saved.anchor
        ?{...entry,id:boundId}:null;
};
const remountedInitialAssistant=(assistants,beforeAssistants,boundId,source,beforeUsers,users)=>{
    const prior=globalThis[Symbol.for('rcmaker.initial.response')];
    if(!source||!boundId||prior?.source!==source||prior.assistant!==boundId
        ||beforeUsers.size!==0||beforeAssistants.size!==0||users.length!==0||assistants.length!==1
        ||globalThis[Symbol.for('rcmaker.initial.response.alias')])return null;
    const entry=assistants[0];
    if(!/^group:assistant:fallback-turn-\d+$/.test(entry.id))return null;
    let conversation;
    try{
        const from=new URL(prior.url),to=new URL(location.href);
        if(from.origin!==to.origin||from.searchParams.has('temporary-chat')||to.searchParams.has('temporary-chat')
            ||!/^\/c\/[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/i.test(to.pathname))return null;
        conversation=decodeURIComponent(from.pathname.slice(3));
        if(!from.pathname.startsWith('/c/')
            ||!/^local-chatgpt:[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/i.test(conversation))return null;
    }catch(_){return null;}
    const anchor=initialAssistantAnchor(entry,conversation);
    if(!anchor)return null;
    globalThis[Symbol.for('rcmaker.initial.response.alias')]={
        source,bound:boundId,native:entry.id,url:String(location.href),conversation,anchor
    };
    prior.url=String(location.href);prior.assistant=entry.id;
    return {...entry,id:boundId};
};
// ChatGPT promotes a streaming message into a stable user/assistant group. Preserve the
// original identity only through one exact native anchor in the accepted user's fresh
// group. A provisional group:assistant:fallback-turn-N keeps that same inner fallback
// anchor when its outer data-turn-key becomes permanent; other group IDs never alias.
// Selection IDs, assistant search units and fallback turns are different renderer
// identities; visible text, DOM position or a merely similar answer cannot establish one.
const promotedAssistant=(assistants,beforeAssistants,boundId,sameGroupId)=>{
    const retained=retainedInitialAssistant(assistants,beforeAssistants,boundId);
    if(retained)return retained;
    const provisionalGroup=/^group:assistant:(fallback-turn-\d+)$/.exec(boundId||'');
    if(!boundId||!sameGroupId||(boundId.startsWith('group:')&&!provisionalGroup)||beforeAssistants.has(boundId)
        ||/^(?:conversation-turn|turn)-\d+$/.test(boundId))return null;
    const anchorId=provisionalGroup?provisionalGroup[1]:boundId;
    const fallback=/^fallback-turn-\d+$/.test(anchorId);
    const attribute=fallback?'data-content-search-turn-key'
        :boundId.endsWith(':assistant')?'data-content-search-unit-key':'data-chatgpt-selection-message-id';
    const aliases=assistants.filter(entry=>entry.id.startsWith('group:assistant:')&&!beforeAssistants.has(entry.id)
        &&!entry.el.parentElement?.closest('[data-turn-key]'))
        .flatMap(entry=>[...entry.el.querySelectorAll('['+attribute+']')]
            .filter(node=>node.getAttribute(attribute)===anchorId
                &&node.closest('[data-turn-key]')===entry.el
                &&!node.closest('.markdown,[data-markdown-text-style],pre,code,blockquote,[data-user-message-bubble],[data-message-author-role="user"],[data-conversation-role="user"],[data-content-search-unit-key$=":user"]')
                &&(fallback||node.closest('[data-content-search-unit-key$=":assistant"],[data-message-author-role="assistant"],[data-conversation-role="assistant"]')))
            .map(()=>entry));
    return aliases.length===1&&aliases[0].id===sameGroupId?{...aliases[0],id:boundId}:null;
};
// Compare a terminal callout action with ChatGPT's own sidebar New Chat action. The
// sidebar supplies the current locale, so this is not a Chinese/English prose test.
// Structure and ownership remain mandatory: an answer merely saying "new chat" is inert.
const compactActionLabel=value=>String(value||'').normalize('NFKC').toLocaleLowerCase()
    .replace(/[\p{P}\p{S}\s]+/gu,'');
const actionWords=value=>String(value||'').normalize('NFKC').toLocaleLowerCase()
    .match(/[\p{L}\p{N}]+/gu)||[];
const oneEditApart=(left,right)=>{
    if(left===right)return true;
    if(Math.abs(left.length-right.length)>1||Math.min(left.length,right.length)<4)return false;
    let i=0,j=0,diff=0;
    while(i<left.length&&j<right.length){
        if(left[i]===right[j]){i++;j++;continue;}
        if(++diff>1)return false;
        if(left.length>right.length)i++;else if(right.length>left.length)j++;else{i++;j++;}
    }
    return diff+(i<left.length||j<right.length?1:0)<=1;
};
const sameActionLabel=(primary,navigation)=>{
    const left=compactActionLabel(primary),right=compactActionLabel(navigation);
    if(!left||!right)return false;
    if((right.length>=2&&left.includes(right))||(left.length>=2&&right.includes(left)))return true;
    const leftWords=actionWords(primary),rightWords=actionWords(navigation);
    return rightWords.length>0&&rightWords.every(word=>leftWords.some(candidate=>oneEditApart(candidate,word)));
};
const sidebarSectionAction=control=>{
    if(!control||control.hasAttribute('aria-haspopup')||control.hasAttribute('aria-pressed')
        ||control.hasAttribute('aria-expanded')||control.hasAttribute('data-composer-navigation-target')
        ||control.getAttributeNames().some(name=>name.startsWith('data-app-action-sidebar-'))
        ||String(control.innerText||'').trim()!==''||!control.querySelector('svg'))return false;
    for(let node=control.parentElement,depth=0;node&&depth<7;node=node.parentElement,depth++){
        const toggles=[...node.querySelectorAll('[data-app-action-sidebar-section-toggle]')];
        if(toggles.length===1&&!toggles[0].contains(control))return true;
    }
    return false;
};
const nativeNewConversationActions=button=>{
    if(!button)return null;
    const label=String(button.getAttribute('aria-label')||button.innerText||button.textContent||'').replace(/\s+/g,' ').trim();
    if(!label)return null;
    const navigation=[...document.querySelectorAll('button[aria-label]')].filter(candidate=>candidate!==button
        &&!candidate.closest('[role="alert"]')&&visible(candidate)&&sidebarSectionAction(candidate));
    const matches=navigation.filter(candidate=>sameActionLabel(label,candidate.getAttribute('aria-label')));
    return {button_label:label,matches};
};
const nativeNewConversationAction=button=>{
    const action=nativeNewConversationActions(button);
    const labels=action?[...new Set(action.matches.map(candidate=>compactActionLabel(candidate.getAttribute('aria-label'))))]:[];
    return action&&action.matches.length>0&&labels.length===1?{button_label:action.button_label,
        navigation_label:String(action.matches[0].getAttribute('aria-label')||'')}:null;
};
// A current-turn danger callout whose sole action matches ChatGPT's localized New Chat
// control proves that this conversation cannot accept another message. It is never Retry.
const conversationReplacementCard=(user,answer,steeringUser=null)=>{
    const stateKey=Symbol.for('rcmaker.conversation.replacement.observation');
    const state=window[stateKey]||(window[stateKey]={card:null,sequence:0,failureId:''});
    if(generationStop()||(!user&&!answer)){state.card=null;return null;}
    const anchor=user?.el||answer?.el;
    const turnSelector='[data-turn-key],[data-content-search-turn-key],[data-turn-id],[data-testid^="conversation-turn-"]';
    const owned=new Set([user?.el?.closest(turnSelector),answer?.el?.closest(turnSelector)].filter(Boolean));
    const userSelector='[data-user-message-bubble],[data-message-author-role="user"],[data-conversation-role="user"],[data-content-search-unit-key$=":user"]';
    const rendered=el=>{
        if(!visible(el))return false;
        for(let node=el;node;node=node.parentElement){
            const style=getComputedStyle(node);
            if(node.hidden||node.hasAttribute('inert')||node.getAttribute('aria-hidden')==='true'
                ||style.display==='none'||style.visibility==='hidden'||Number(style.opacity||1)===0)return false;
        }
        return true;
    };
    const candidates=[...document.querySelectorAll('aside[role="alert"]')].filter(card=>{
        if(steeringUser&&!afterSteeringUser(steeringUser,card))return false;
        if(!rendered(card)||card.closest('.markdown,[data-markdown-text-style],pre,code,blockquote,'+userSelector)
            ||!card.classList.contains('text-danger')||!card.classList.contains('border-text-danger/20'))return false;
        const owner=card.closest(turnSelector);
        if(owner&&!owned.has(owner)){
            const group=card.closest('[data-turn-key]');
            const inner=group?[...group.querySelectorAll('[data-content-search-turn-key]')]
                .filter(node=>node.closest('[data-turn-key]')===group):[];
            if(!group||!owned.has(group)||inner.length!==1||inner[0]!==owner)return false;
        }
        if(!owner&&(!card.closest('main')||!(anchor.compareDocumentPosition(card)&Node.DOCUMENT_POSITION_FOLLOWING)))return false;
        return true;
    }).map(card=>{
        const buttons=[...card.querySelectorAll('button')].filter(rendered);
        if(buttons.length!==1||buttons[0].getAttribute('type')!=='button'
            ||card.querySelector('a[href],input,select,textarea,[contenteditable="true"]'))return null;
        const action=nativeNewConversationAction(buttons[0]);
        if(!action)return null;
        const owner=card.closest(turnSelector);
        const descriptor={user_id:user?.id||'',response_id:answer?.id||'',turn_id:String(owner?.getAttribute('data-turn-key')
            ||owner?.getAttribute('data-content-search-turn-key')||owner?.getAttribute('data-turn-id')
            ||owner?.getAttribute('data-testid')||''),available:true,...action};
        descriptor.fingerprint=JSON.stringify([descriptor.user_id,descriptor.response_id,descriptor.turn_id,
            descriptor.button_label,descriptor.navigation_label]);
        return {card,button:buttons[0],descriptor};
    }).filter(Boolean);
    if(candidates.length!==1){state.card=null;return null;}
    const observed=candidates[0];
    if(state.card!==observed.card){
        state.card=observed.card;state.failureId=String(Date.now())+':'+String(++state.sequence);
    }
    observed.descriptor.failure_id=state.failureId;
    return observed;
};
// Network-error cards are native alert chrome, never prose in an assistant answer or user bubble.
// The current stopped-generation error component is identified by its owned alert shell
// and sole non-navigation retry action, independently of its localized timeout/error text.
// Keep the old renderer's complete labels as a compatibility fallback, never as prose tests.
// Keep the observed latest response identity, including grouped agent turns, as the UI boundary.
const networkErrorCard=(user,answer,allowMessageStream=false,steeringUser=null)=>{
    const stateKey=Symbol.for('rcmaker.network.error.observation');
    const state=window[stateKey]||(window[stateKey]={card:null,sequence:0,failureId:''});
    if(generationStop()||(!user&&!answer)){state.card=null;return null;}
    const anchor=user?.el||answer?.el;
    const turnSelector='[data-turn-key],[data-content-search-turn-key],[data-turn-id],[data-testid^="conversation-turn-"]';
    const owned=new Set([user?.el?.closest(turnSelector),answer?.el?.closest(turnSelector)].filter(Boolean));
    const userSelector='[data-user-message-bubble],[data-message-author-role="user"],[data-conversation-role="user"],[data-content-search-unit-key$=":user"]';
    const rendered=el=>{
        if(!visible(el))return false;
        for(let node=el;node;node=node.parentElement){
            const style=getComputedStyle(node);
            if(node.hidden||node.hasAttribute('inert')||node.getAttribute('aria-hidden')==='true'
                ||style.display==='none'||style.visibility==='hidden'||Number(style.opacity||1)===0)return false;
        }
        return true;
    };
    const norm=value=>String(value||'').replace(/\s+/g,' ').trim();
    const candidates=[...document.querySelectorAll('[role="alert"]')].filter(card=>{
        if(steeringUser&&!afterSteeringUser(steeringUser,card))return false;
        if(!rendered(card)||card.closest('.markdown,[data-markdown-text-style],pre,code,blockquote,'+userSelector))return false;
        const owner=card.closest(turnSelector);
        if(owner&&!owned.has(owner)){
            // Agent pages group the current user/assistant under a stable data-turn-key,
            // with one fallback search turn nested inside it. Keep the exact outer group
            // and unique inner turn together; a foreign or historical nested group fails.
            const group=card.closest('[data-turn-key]');
            const inner=group?[...group.querySelectorAll('[data-content-search-turn-key]')]
                .filter(node=>node.closest('[data-turn-key]')===group):[];
            if(!group||!owned.has(group)||inner.length!==1||inner[0]!==owner)return false;
        }
        if(!owner&&(!card.closest('main')||!(anchor.compareDocumentPosition(card)&Node.DOCUMENT_POSITION_FOLLOWING)))return false;
        return true;
    }).map(card=>{
        const copy=card.cloneNode(true);copy.querySelectorAll('button,svg').forEach(child=>child.remove());
        const label=norm(copy.textContent);
        const buttons=[...card.querySelectorAll('button')].filter(rendered);
        const nativeRetryShell=String(card.tagName||'').toUpperCase()==='ASIDE'
            &&card.getAttribute('role')==='alert'&&card.classList.contains('text-danger')
            &&card.classList.contains('border-text-danger/20')&&buttons.length===1
            &&buttons[0].getAttribute('type')==='button'
            &&!card.querySelector('a[href],input,select,textarea,[contenteditable="true"]');
        const legacyLabel=/^(?:A network error occurred[.!]?\s*Please check your connection and try again[.!]?|Network error[.!]?|发生网络错误[。！]?\s*请检查(?:你的|您的)?(?:网络)?连接(?:，|,)?(?:然后)?(?:重试|再试一次)[。！]?|网络错误[。！]?(?:\s*请检查(?:你的|您的)?(?:网络)?连接(?:，|,)?(?:然后)?(?:重试|再试一次)[。！]?)?)$/i.test(label);
        const streamLabel=allowMessageStream&&/^(?:消息流中的错误|訊息串流發生錯誤|Error in message stream|Error in the message stream)(?:\s|$)/i.test(label);
        if(!nativeRetryShell&&!legacyLabel&&!streamLabel)return null;
        // A New Chat CTA is terminal conversation replacement, never native Retry.
        if(buttons.length===1&&(nativeNewConversationActions(buttons[0])?.matches.length||0)>0)return null;
        const button=buttons.length===1&&(nativeRetryShell||/^(?:Retry|Try again|重试|重試|再试一次|再試一次)$/i.test(
            norm(buttons[0].getAttribute('aria-label')||buttons[0].textContent)))?buttons[0]:null;
        const buttonLabel=button?norm(button.getAttribute('aria-label')||button.textContent):'';
        const descriptor={user_id:user?.id||'',response_id:answer?.id||'',label,button_label:buttonLabel,
            available:!!button&&!button.disabled&&button.getAttribute('aria-disabled')!=='true'};
        if(allowMessageStream)descriptor.allow_message_stream=true;
        descriptor.fingerprint=JSON.stringify([descriptor.user_id,descriptor.response_id,label,buttonLabel]);
        return {card,button,descriptor};
    }).filter(Boolean);
    if(candidates.length!==1){state.card=null;return null;}
    const observed=candidates[0];
    // A card survives repeated polls and worker reconnects. A genuinely new failure follows
    // a running/no-error snapshot or a new card node; it receives a separate bounded intent.
    if(state.card!==observed.card){
        state.card=observed.card;state.failureId=String(Date.now())+':'+String(++state.sequence);
    }
    observed.descriptor.failure_id=state.failureId;
    return observed;
};
const composerText=el=>('value'in el?String(el.value||''):[...el.childNodes].map(node=>String(node.textContent||'')).join('\n')).replace(/\u00a0/g,' ');
const artifactAnchor=el=>{if(!el||String(el.tagName||'').toLowerCase()!=='a')return false;const raw=String(el.getAttribute('href')||'').trim(),download=String(el.getAttribute('download')||'').trim();return raw!==''&&(download!==''||/^sandbox:\/+(?:mnt\/data)\//i.test(raw)||/\/mnt\/data\//i.test(raw)||/\/backend-api\/(?:files|estuary\/content)(?:\/|\?|$)/i.test(raw));};
// Recognize the observed native recovery shell by structure, independent of its language.
// Quoted markup in model/user text remains transcript content, even with matching classes.
const nativeRecoveryPanel=el=>{
    if(el?.nodeType!==Node.ELEMENT_NODE)return null;
    const panel=el.closest('[role="status"]');
    if(!panel||!panel.querySelector('.text-chatgpt-recovery')
        ||panel.closest('.markdown,[data-markdown-text-style],pre,code,blockquote,[data-user-message-bubble],[data-message-author-role="user"],[data-conversation-role="user"],[data-content-search-unit-key$=":user"]'))return null;
    return panel;
};
// Clone only roots containing platform recovery chrome; never alter the live conversation DOM.
const withoutNativeRecovery=root=>{
    if(nativeRecoveryPanel(root))return root.cloneNode(false);
    const panels=[...root.querySelectorAll('.text-chatgpt-recovery')].map(nativeRecoveryPanel).filter(Boolean);
    if(panels.length===0)return root;
    const copy=root.cloneNode(true);
    [...copy.querySelectorAll('.text-chatgpt-recovery')].map(nativeRecoveryPanel).filter(Boolean).forEach(panel=>panel.remove());
    return copy;
};
// Generic activity/accessibility chrome can remain after a Markdown-less shell stops.
// Exclude it from fallback transcripts too; authored Markdown containing the same words stays intact.
const nativeStatusChrome=el=>el.nodeType===Node.ELEMENT_NODE
    &&!el.closest('.markdown,[data-markdown-text-style]')
    &&([...el.classList].includes('sr-only')||el.hasAttribute('data-streaming-response-status')
        ||el.getAttribute('role')==='status'||el.getAttribute('aria-busy')==='true');
const ignored=el=>['BUTTON','SCRIPT','STYLE','SVG','SOURCE'].includes(el.nodeName)
    ||nativeRecoveryPanel(el)!==null||nativeStatusChrome(el)
    ||el.hasAttribute?.('data-footnote-backref')
    ||el.getAttribute?.('aria-hidden')==='true'||el.hasAttribute?.('hidden')||el.hasAttribute?.('inert')
    ||(el.nodeType===Node.ELEMENT_NODE&&getComputedStyle(el).display==='none')
    ||(el.nodeType===Node.ELEMENT_NODE&&getComputedStyle(el).visibility==='hidden')
    ||(el.nodeType===Node.ELEMENT_NODE&&Number(getComputedStyle(el).opacity||1)===0);
// Preserve the live renderer's visibility rules when removing recovery chrome from a fallback
// container. Detached clone.textContent would also include its hidden/private descendants.
const transcriptVisibleText=root=>{
    if(nativeRecoveryPanel(root)||nativeStatusChrome(root))return '';
    if(![...root.querySelectorAll('.text-chatgpt-recovery')].some(node=>nativeRecoveryPanel(node))
        &&![...root.querySelectorAll('.sr-only,[data-streaming-response-status],[role="status"],[aria-busy="true"]')].some(nativeStatusChrome))
        return String(root.innerText||'');
    const read=node=>{
        if(node.nodeType===Node.TEXT_NODE)return String(node.nodeValue||'');
        if(node.nodeType!==Node.ELEMENT_NODE||ignored(node))return '';
        if(node.tagName==='BR')return '\n';
        const text=[...node.childNodes].map(read).join('');
        return /^(?:DIV|P|LI|UL|OL|H[1-6]|PRE|BLOCKQUOTE|TABLE|TR)$/.test(node.tagName)?'\n'+text+'\n':text;
    };
    return read(root).replace(/\n{3,}/g,'\n\n').trim();
};
let markdownRunning=false;
let legacyMetricCards=false;
let metricCardsObserved=false;
let syntheticTableCell=false;
const children=el=>[...el.childNodes].filter(n=>n.nodeType===Node.TEXT_NODE?String(n.nodeValue||'').length>0:(n.nodeType===Node.ELEMENT_NODE&&!ignored(n)));
const inline=(el,tail)=>{const cs=children(el);let out='';for(let i=0;i<cs.length;i++)out+=md(cs[i],tail&&i===cs.length-1);return out};
// Escape rendered prose, not authored code or math: literal Markdown punctuation is visible text.
const markdownLiteral=(value,inTable=false)=>{
    let text=String(value).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;')
        .replace(/[\\`*_~\[\]$]/g,'\\$&')
        .replace(/(^|\n)([ \t]*)(#{1,6}(?=\s|$)|[+-](?=\s)|-{3,}(?=[ \t]*(?:\n|$))|=+(?=[ \t]*(?:\n|$)))/g,'$1$2\\$3')
        .replace(/(^|\n)([ \t]*)(\d+)([.)])(?=\s)/g,'$1$2$3\\$4');
    return inTable||syntheticTableCell?text:text.replace(/\|/g,'\\|');
};
const markdownTarget=value=>String(value).replace(/[\s<>\\()]/g,char=>char==='('?'%28':char===')'?'%29':encodeURIComponent(char));
const markdownTitle=el=>{const title=el.getAttribute('title');return title?' "'+String(title).replace(/\\/g,'\\\\').replace(/"/g,'\\"').replace(/[\r\n]/g,' ')+'"':'';};
// Blank lines are meaningful in code. Normalize block spacing only outside fenced regions,
// including fences nested in lists/quotes and an unfinished streaming code block.
const normalizeMarkdown=value=>{
    const lines=String(value).split('\n'),out=[];let fence=null,empty=0;
    for(const line of lines){
        const match=line.replace(/^(?:[ \t]*>[ \t]?)+/,'').trimStart().match(/^(`{3,}|~{3,})(.*)$/);
        const wasFenced=fence!==null;
        if(match){
            if(fence&&match[1][0]===fence[0]&&match[1].length>=fence.length&&match[2].trim()==='')fence=null;
            else if(!fence)fence=match[1];
        }
        if(!wasFenced&&!fence&&line.trim()===''){if(++empty>1)continue;}else empty=0;
        out.push(line);
    }
    return out.join('\n');
};
const fencedMarkdown=(value,language,tail)=>{
    const code=String(value);let length=3;
    for(const match of code.matchAll(/`+/g))length=Math.max(length,match[0].length+1);
    const fence='`'.repeat(length);
    return '\n\n'+fence+language+'\n'+code+(tail?'':'\n'+fence+'\n\n');
};
const inlineCode=(el,tail)=>{
    let value=String(el.textContent||'').replace(/[\r\n]+/g,' ');
    if(markdownRunning&&tail)value=value.replace(/[A-Za-z0-9_$]+$/,'');
    let length=1;for(const match of value.matchAll(/`+/g))length=Math.max(length,match[0].length+1);
    const fence='`'.repeat(length),pad=/^`|`$/.test(value)||(/^ | $/.test(value)&&/[^ ]/.test(value))?' ':'';
    return fence+pad+value+(tail?'':pad+fence);
};
const listNumbers=(list,items)=>{
    const parse=value=>/^-?\d+$/.test(String(value||''))&&Number.isSafeInteger(Number(value))?Number(value):null;
    let current=parse(list.getAttribute('start'))??1;
    return items.map(item=>{current=parse(item.getAttribute('value'))??current;return current++;});
};
// Search citations contain decorative site favicons, not assistant-authored images.
// Recognize the observed icon endpoint without treating every small image as chrome.
const citationIcon=el=>{
    if(legacyCitations)return false;
    if(el.tagName?.toLowerCase()!=='img')return false;
    try{const url=new URL(String(el.getAttribute('src')||''));return url.hostname==='www.google.com'&&url.pathname==='/s2/favicons';}catch(_error){return false;}
};
const imageTarget=el=>{if(citationIcon(el))return '';const src=String(el.getAttribute('src')||'').trim();return /^https?:\/\//i.test(src)&&!/\/backend-api\//i.test(src)?src:'';};
// Compact inline citation widgets may contain block-styled label/count descendants.
// Keep them atomic and inline; only an actual visible source anchor can supply a URL.
const citationWidget=el=>{
    if(legacyCitations)return null;
    const tag=el.tagName?.toLowerCase();
    if(!['span','a','div'].includes(tag)||tag==='div'&&!String(getComputedStyle(el).display).startsWith('inline'))return null;
    if(tag==='a'&&artifactAnchor(el))return null;
    if(String(el.textContent||'').length>160)return null;
    const images=[...el.querySelectorAll('img')];
    if(!images.some(citationIcon)||images.some(image=>!citationIcon(image))
        ||el.querySelector('p,pre,table,ul,ol,blockquote'))return null;
    const read=node=>{
        if(node.nodeType===Node.TEXT_NODE)return String(node.nodeValue||'');
        if(node.nodeType!==Node.ELEMENT_NODE||ignored(node)||node.tagName?.toLowerCase()==='img'
            ||node.tagName?.toLowerCase()==='a'&&artifactAnchor(node))return '';
        const value=[...node.childNodes].map(read).join('');
        return node.tagName?.toLowerCase()==='div'?' '+value+' ':value;
    };
    const label=read(el).replace(/\s+/g,' ').trim();
    if(!label)return null;
    const anchors=[...(tag==='a'?[el]:[]),...el.querySelectorAll('a')].filter(anchor=>{
        for(let parent=anchor;parent;parent=parent.parentElement){if(ignored(parent))return false;if(parent===el)break;}
        return /^https?:\/\//i.test(String(anchor.getAttribute('href')||''))&&!artifactAnchor(anchor);
    });
    const targets=[...new Set(anchors.map(anchor=>String(anchor.getAttribute('href'))))];
    return {label,href:targets.length===1?targets[0]:''};
};
// Image/divider-only answers have no innerText. Require an actual visible content node;
// empty emphasis/code shells must not become completion evidence merely from delimiters.
const hasNonTextContent=root=>[root,...root.querySelectorAll('img'),...root.querySelectorAll('hr')].some(node=>{
    if(!['img','hr'].includes(node.tagName.toLowerCase())||citationIcon(node))return false;
    for(let parent=node;parent;parent=parent.parentElement){if(ignored(parent)||artifactAnchor(parent))return false;if(parent===root)break;}
    return true;
});
// KaTeX retains the author's TeX in MathML annotations. Read it only from a visible formula
// container so the visual/math-accessibility copies do not appear twice in the response.
const mathSource=el=>{
    const classes=[...el.classList];
    if(el.tagName.toLowerCase()!=='math'&&!classes.includes('katex')&&!classes.includes('katex-display'))return null;
    const annotation=[...el.querySelectorAll('annotation')].find(node=>node.getAttribute('encoding')==='application/x-tex');
    const value=String(annotation?.textContent||'').trim();
    return value?{value,display:classes.includes('katex-display')||el.getAttribute('display')==='block'}:null;
};
const footnoteLabel=value=>{let label=String(value);try{label=decodeURIComponent(label);}catch(_error){}return label.replace(/^#?user-content-fn-/,'').replace(/[\\\[\]\r\n]/g,'_');};
const listItem=(el,ordered,ordinal,tail)=>{
    // ChatGPT wraps code cards in several block containers. Collapse their repeated blank
    // boundaries before indenting, or the indentation prevents the final cleanup from seeing them.
    const value=normalizeMarkdown(inline(el,tail)).trim();
    const marker=ordered?String(ordinal)+'. ':'- ';
    const checkbox=[...el.querySelectorAll('input')].find(input=>input.getAttribute('type')==='checkbox'&&input.closest('li')===el&&!ignored(input));
    return marker+(checkbox?(checkbox.checked?'[x] ':'[ ] '):'')+value.replace(/\n/g,'\n'+' '.repeat(marker.length));
};
// HTML tables need explicit row/column boundaries; recursive cell text loses that structure.
// Keep one physical Markdown line per row, retaining inline formatting inside each cell.
const markdownTable=el=>{
    const rows=[...el.querySelectorAll('tr')].filter(row=>{
        if(row.closest('table')!==el)return false;
        for(let parent=row;parent&&parent!==el;parent=parent.parentElement)if(ignored(parent))return false;
        return true;
    }).map(row=>[...row.children].filter(cell=>['td','th'].includes(cell.tagName.toLowerCase())&&!ignored(cell)))
        .filter(cells=>cells.length>0);
    if(rows.length===0)return '';
    const width=Math.max(...rows.map(cells=>cells.length));
    const cellValue=cell=>inline(cell,false).trim().replace(/\r\n?/g,'\n').replace(/[ \t]*\n(?:[ \t]*\n)*[ \t]*/g,'<br>')
        .replace(/(\\*)\|/g,(_,slashes)=>slashes+(slashes.length%2===0?'\\':'\\\\')+'|');
    const line=values=>'| '+Array.from({length:width},(_,index)=>values[index]||'').join(' | ')+' |';
    const alignment=Array.from({length:width},(_,index)=>{
        const cell=rows[0][index];
        const align=cell?String(cell.getAttribute('align')||getComputedStyle(cell).textAlign||'').toLowerCase():'';
        return align==='center'?':---:':align==='right'?'---:':align==='left'?':---':'---';
    });
    const values=rows.map(cells=>line(cells.map(cellValue)));
    values.splice(1,0,line(alignment));
    const caption=[...el.children].find(child=>child.tagName.toLowerCase()==='caption'&&!ignored(child));
    return '\n\n'+(caption?inline(caption,false).trim()+'\n\n':'')+values.join('\n')+'\n\n';
};
// DIL uses headings for metric values inside a Grid, not document sections. Keep the
// component's label/value relationships without depending on its generated CSS hash
// or viewport width. Other grids retain their content as one atomic layout block.
const metricCardGrid=el=>{
    if(legacyMetricCards||el.tagName?.toLowerCase()!=='div'
        ||![...el.classList].some(name=>name.startsWith('Grid-')))return null;
    let owner=el.parentElement;
    while(owner&&![...owner.classList].some(name=>name.startsWith('DilResponseRoot-')||name.startsWith('_DilResponseRoot')))owner=owner.parentElement;
    if(!owner)return null;
    metricCardsObserved=true;
    const meaningful=node=>children(node).filter(child=>child.nodeType!==Node.TEXT_NODE||String(child.nodeValue||'').trim()!=='');
    const items=meaningful(el),cards=[];
    let pending=items.length===0;
    for(const item of items){
        if(item.nodeType!==Node.ELEMENT_NODE||item.tagName.toLowerCase()!=='div')return {cards:null,pending:false};
        let parts=meaningful(item);
        while(parts.length===1&&parts[0].nodeType===Node.ELEMENT_NODE&&parts[0].tagName.toLowerCase()==='div')parts=meaningful(parts[0]);
        if(parts.length===0){pending=true;continue;}
        if(parts.length>2||parts[0].nodeType!==Node.ELEMENT_NODE||parts[0].tagName.toLowerCase()!=='p'
            ||parts.length===2&&(parts[1].nodeType!==Node.ELEMENT_NODE||!/^h[1-6]$/i.test(parts[1].tagName)))return {cards:null,pending:false};
        if(parts.some(part=>part.querySelector('p,div,table,ul,ol,pre,blockquote,h1,h2,h3,h4,h5,h6')))return {cards:null,pending:false};
        if(parts.length<2||parts.some(part=>!inline(part,false).trim())){pending=true;continue;}
        cards.push(parts);
    }
    return {cards:pending?null:cards,pending};
};
// Use the same table-cell escaping for rendered prose and literal code. Synthetic
// cells are <p>/<h1>, so their text nodes need the <td>/<th> pipe handling explicitly.
const metricCardTable=cards=>{
    // GFM cannot faithfully represent an odd literal backslash before a pipe in a
    // table code span. Preserve the exact code in labelled list items instead.
    if(cards.some(card=>card.some(part=>[...part.querySelectorAll('code')].some(code=>/\\\|/.test(code.textContent||''))))){
        return '\n\n'+cards.map(card=>'- '+(inline(card[0],false).trim()+': '+inline(card[1],false).trim()).replace(/\n/g,'\n  ')).join('\n')+'\n\n';
    }
    const cell=el=>inline(el,false).trim().replace(/\r\n?/g,'\n')
        .replace(/[ \t]*\n(?:[ \t]*\n)*[ \t]*/g,'<br>')
        .replace(/(\\*)\|/g,(_,slashes)=>slashes+(slashes.length%2===0?'\\':'\\\\')+'|');
    const line=values=>'| '+values.join(' | ')+' |';
    const previous=syntheticTableCell;
    syntheticTableCell=true;
    try{return '\n\n'+[line(cards.map(card=>cell(card[0]))),line(cards.map(()=>'---')),line(cards.map(card=>cell(card[1])))].join('\n')+'\n\n';}
    finally{syntheticTableCell=previous;}
};
const md=(node,tail=false)=>{
    if(node.nodeType===Node.TEXT_NODE){
        const text=String(node.nodeValue||'').replace(/\u00a0/g,' ');
        const inTable=!!node.parentElement?.closest('td,th');
        if(!markdownRunning||!tail||node.parentElement?.closest('pre,code,a'))return markdownLiteral(text,inTable);
        // A trailing raw link/autolink can hydrate into a download card and disappear from
        // Markdown. Hold that ambiguous suffix, rather than buffering the whole paragraph/list.
        const marker=/(?:^|[^\\])(!?\[|`+|\*+|<(?=[A-Za-z/])|https?:\/\/)/.exec(text);
        return markdownLiteral(marker?text.slice(0,marker.index+marker[0].length-marker[1].length):text,inTable);
    }
    if(node.nodeType!==Node.ELEMENT_NODE)return '';
    const el=node;
    if(ignored(el))return '';
    const tag=el.tagName.toLowerCase();
    const grid=metricCardGrid(el);
    if(grid){
        if(markdownRunning&&(tail||grid.pending))return '';
        if(grid.cards?.length)return metricCardTable(grid.cards);
    }
    const citation=citationWidget(el);
    if(citation){
        if(markdownRunning&&tail)return '';
        const label=markdownLiteral(citation.label,!!el.closest('td,th'));
        return citation.href?' ['+label+']('+markdownTarget(citation.href)+')':' ('+label+')';
    }
    if(tag==='br')return '  \n';
    if(tag==='hr')return '\n\n---\n\n';
    const formula=mathSource(el);
    if(formula)return formula.display?'\n\n$$\n'+formula.value+'\n$$\n\n':'$'+formula.value+'$';
    if(tag==='img'){
        if(citationIcon(el))return '';
        if(markdownRunning&&tail)return '';
        const alt=markdownLiteral(String(el.getAttribute('alt')||''),!!el.closest('td,th')),src=imageTarget(el);
        return src?'!['+alt+']('+markdownTarget(src)+markdownTitle(el)+')':alt;
    }
    // A growing table can add columns and replace its header. Commit it only once the block
    // settles, as the semantic streaming ledger already does for the current draft tail.
    if(tag==='table')return markdownRunning&&tail?'':markdownTable(el);
    if(tag==='pre'){
        const code=el.querySelector('code')||el;
        const m=String(code.className||'').match(/(?:^|\s)language-([^\s]+)/);
        return fencedMarkdown(code.textContent,m?m[1]:'',tail);
    }
    // The streaming renderer can replace a partially typed identifier (e.g. q_ -> quantity).
    // Keep completed code words flowing, but hold the last identifier until its boundary settles.
    // Current ChatGPT code cards render a block-level CodeContent element without <pre>.
    // Treat that renderer as a fenced block so multiline snippets remain valid Markdown.
    if(tag==='code'&&[...el.classList].some(name=>name.startsWith('CodeContent-'))){
        return fencedMarkdown(el.textContent,'',tail);
    }
    if(tag==='code')return inlineCode(el,tail);
    if(tag==='strong'||tag==='b')return '**'+inline(el,tail)+(tail?'':'**');
    if(tag==='em'||tag==='i')return '*'+inline(el,tail)+(tail?'':'*');
    if(tag==='del'||tag==='s'||tag==='strike')return '~~'+inline(el,tail)+(tail?'':'~~');
    if(tag==='sup'&&[...el.querySelectorAll('a')].some(anchor=>anchor.hasAttribute('data-footnote-ref')))return inline(el,tail);
    if(tag==='sub'||tag==='sup'||tag==='u'||tag==='mark'){const value=inline(el,tail);return value?'<'+tag+'>'+value+(tail?'':'</'+tag+'>'):'';}
    if(tag==='a'){
        if(artifactAnchor(el))return '';
        if(markdownRunning&&tail)return '';
        const href=String(el.getAttribute('href')||'');
        if(el.hasAttribute('data-footnote-ref')&&/^#user-content-fn-/.test(href))return '[^'+footnoteLabel(href)+']';
        return href?'['+inline(el,tail)+']('+markdownTarget(href)+markdownTitle(el)+')':inline(el,tail);
    }
    if(/^h[1-6]$/.test(tag))return '#'.repeat(Number(tag[1]))+' '+inline(el,tail)+'\n\n';
    if(tag==='blockquote')return normalizeMarkdown(inline(el,tail)).trim().split('\n').map(v=>v?'> '+v:'>').join('\n')+'\n\n';
    if(tag==='section'&&el.hasAttribute('data-footnotes')){
        return '\n\n'+[...el.querySelectorAll('li')].filter(item=>/^user-content-fn-/.test(String(item.getAttribute('id')||'')))
            .map(item=>'[^'+footnoteLabel(item.getAttribute('id'))+']: '+normalizeMarkdown(inline(item,false)).trim().replace(/\n/g,'\n    ')).join('\n\n')+'\n\n';
    }
    if(tag==='ul'||tag==='ol'){
        const items=[...el.children].filter(c=>c.tagName.toLowerCase()==='li');
        // A nested list may follow text directly inside <li>; it still starts a new Markdown line.
        const boundary=el.closest('li')?'\n':'';
        const numbers=listNumbers(el,items);
        // Markdown renderers ignore later explicit numbers within one list. Split a reset
        // into a new list so HTML <li value> retains its visible numbering too.
        return boundary+items.map((li,i)=>(i?(tag==='ol'&&numbers[i]!==numbers[i-1]+1?'\n\n<!-- -->\n\n':'\n'):'')
            +listItem(li,tag==='ol',numbers[i],tail&&i===items.length-1)).join('')+'\n\n';
    }
    if(tag==='li')return inline(el,tail);
    const content=inline(el,tail);
    return ['p','div','section','article'].includes(tag)?content+'\n\n':content;
};
const toMarkdown=(root,running)=>{
    markdownRunning=!!running;
    // data-start/data-end and *_streamingTextBlock mark the growing source block, often a
    // whole multi-item list. Its visible prefix must stream while it is still growing.
    // md keeps unfinished delimiters open and buffers only ambiguous link/card tails.
    let value=normalizeMarkdown(md(root,!!running)).trim();
    // The current renderer exposes a zero-padded ordinal (001, 008, ...) before
    // hydrating the next list item. That placeholder is replaced by "8. text"
    // rather than appended, so it cannot be committed to an append-only stream.
    if(running)value=value.replace(/(?:^|\n)[ \t]*\d{1,6}[.)]?[ \t]*$/u,'').trimEnd();
    markdownRunning=false;
    return value;
};
// Source positions and original node identities survive file-card moves and root merging.
// Never use visible indices: removal of a preview would reassign its identity to the next paragraph.
const semanticMarkdownSegments=(roots,running,responseId)=>{
    const registry=globalThis.__RCMAKER_MARKDOWN_NODES__??={document,next:0,epoch:Date.now()+':'+Math.random().toString(36).slice(2),ids:new WeakMap()};
    const key=node=>{let id=registry.ids.get(node);if(id===undefined){id=registry.next++;registry.ids.set(node,id);}return responseId+':dom:'+registry.epoch+':'+id;};
    const blockTags=new Set(['address','article','aside','blockquote','div','dl','fieldset','figcaption','figure','footer','form','h1','h2','h3','h4','h5','h6','header','hr','li','main','nav','ol','p','pre','section','table','ul']);
    const range=el=>{
        const start=el.getAttribute?.('data-start'),end=el.getAttribute?.('data-end');
        if(start===null||start===undefined||end===null||end===undefined||String(start).trim()===''||String(end).trim()==='')return {};
        const source_start=Number(start),source_end=Number(end);
        return Number.isSafeInteger(source_start)&&Number.isSafeInteger(source_end)&&source_start>=0&&source_end>=source_start?{source_start,source_end}:{};
    };
    const text=node=>{
        if(node.nodeType===Node.TEXT_NODE)return String(node.nodeValue||'').replace(/\u00a0/g,' ');
        if(node.nodeType!==Node.ELEMENT_NODE||ignored(node)||node.tagName?.toLowerCase()==='a'&&artifactAnchor(node))return '';
        const citation=citationWidget(node);if(citation)return ' '+citation.label;
        if(node.tagName?.toLowerCase()==='br')return '\n';
        if(node.tagName?.toLowerCase()==='img')return citationIcon(node)?'':String(node.getAttribute('alt')||'');
        const formula=mathSource(node);if(formula)return formula.value;
        const value=children(node).map(text).join('');
        return blockTags.has(String(node.tagName||'').toLowerCase())?'\n'+value+'\n':value;
    };
    const linkState=node=>{
        const anchors=[...(node.tagName?.toLowerCase()==='a'?[node]:[]),...node.querySelectorAll('a')]
            .filter(anchor=>{
                if(artifactAnchor(anchor)||!String(anchor.textContent||'').trim())return false;
                for(let parent=anchor;parent;parent=parent.parentElement){if(ignored(parent))return false;if(parent===node)break;}
                return true;
            });
        const images=[...(node.tagName?.toLowerCase()==='img'?[node]:[]),...node.querySelectorAll('img')].filter(image=>{
            if(!imageTarget(image))return false;
            for(let parent=image;parent;parent=parent.parentElement){if(ignored(parent)||artifactAnchor(parent))return false;if(parent===node)break;}
            return true;
        });
        return {pending_links:anchors.some(anchor=>!String(anchor.getAttribute('href')||'').trim()),
            link_targets:[...anchors.map(anchor=>String(anchor.getAttribute('href')||'')).filter(Boolean),...images.map(imageTarget)]};
    };
    const segments=[];
    const push=(node,tag,markdown,group=null)=>{
        segments.push({key:key(node),tag,markdown,text:text(node).replace(/\n{3,}/g,'\n\n').trim(),
            ...range(node),...linkState(node),...(group?{group}:{}),streamable:false});
    };
    const flatten=root=>{
        if(nativeRecoveryPanel(root))return;
        const grid=metricCardGrid(root);
        if(grid){
            push(root,'rich-layout',toMarkdown(root,false));
            segments[segments.length-1].pending_layout=grid.pending;
            return;
        }
        // Only layout containers may be flattened. A root list/quote/math block owns its
        // delimiters too; flattening its children would drop them from the streamed answer.
        if(!['div','section','article'].includes(root.tagName.toLowerCase())||root.hasAttribute('data-footnotes')||mathSource(root)||citationWidget(root)){
            push(root,root.tagName.toLowerCase(),toMarkdown(root,false));return;
        }
        const nodes=children(root);
        if(!nodes.some(node=>node.nodeType===Node.ELEMENT_NODE&&blockTags.has(node.tagName.toLowerCase()))){
            push(root,'root',toMarkdown(root,false));return;
        }
        let inline=[];
        const flush=()=>{
            if(inline.length===0)return;
            markdownRunning=false;
            const value=normalizeMarkdown(inline.map(node=>md(node,false)).join('')).trim();
            if(value){
                const first=inline[0],links=inline.filter(node=>node.nodeType===Node.ELEMENT_NODE).map(linkState);
                const ranges=inline.filter(node=>node.nodeType===Node.ELEMENT_NODE)
                    .flatMap(node=>[node,...node.querySelectorAll('[data-start][data-end]')]).map(range)
                    .filter(item=>'source_start' in item);
                segments.push({key:key(first),tag:'inline',markdown:value,text:inline.map(text).join('').trim(),
                    pending_links:links.some(item=>item.pending_links),link_targets:links.flatMap(item=>item.link_targets),
                    ...(ranges.length?{source_start:Math.min(...ranges.map(item=>item.source_start)),source_end:Math.max(...ranges.map(item=>item.source_end))}:{}),streamable:false});
            }
            inline=[];
        };
        for(const node of nodes){
            if(node.nodeType!==Node.ELEMENT_NODE||!blockTags.has(node.tagName.toLowerCase())||citationWidget(node)){inline.push(node);continue;}
            flush();const tag=node.tagName.toLowerCase();
            const wrapper=['div','section','article'].includes(tag)&&!node.hasAttribute('data-footnotes')&&!mathSource(node)&&!('source_start' in range(node))
                &&children(node).some(child=>child.nodeType===Node.ELEMENT_NODE&&blockTags.has(child.tagName.toLowerCase()));
            if(wrapper||metricCardGrid(node)){flatten(node);continue;}
            const items=tag==='ul'||tag==='ol'?[...node.children].filter(child=>child.tagName.toLowerCase()==='li'):[];
            if(items.length){
                const group=key(node)+':list';
                const numbers=listNumbers(node,items);
                let reset=0;
                items.forEach((item,index)=>{
                    markdownRunning=false;
                    const newList=tag==='ol'&&index>0&&numbers[index]!==numbers[index-1]+1;
                    if(newList)reset++;
                    push(item,tag+':item',(newList?'<!-- -->\n\n':'')+listItem(item,tag==='ol',numbers[index],false).trim(),group+(reset?':'+reset:''));
                });
            }else push(node,tag,toMarkdown(node,false));
        }
        flush();
    };
    roots.forEach(flatten);
    return segments.map((segment,index)=>({...segment,streamable:index<segments.length-1&&!segment.pending_links&&!segment.pending_layout}));
};
JS
            . $documentGuard . $body . '})()';
    }
}
