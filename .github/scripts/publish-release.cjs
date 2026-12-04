'use strict';

const fs = require('node:fs');
const fsp = require('node:fs/promises');
const path = require('node:path');
const { createHash } = require('node:crypto');
const { createInflateRaw } = require('node:zlib');
const { Transform } = require('node:stream');
const { pipeline } = require('node:stream/promises');

const PRODUCT = 'rcmaker-codex-gateway';
const TARGETS = Object.freeze([
    { platform: 'linux', arch: 'x86_64', format: 'ELF' },
    { platform: 'linux', arch: 'aarch64', format: 'ELF' },
    { platform: 'macos', arch: 'x86_64', format: 'Mach-O' },
    { platform: 'macos', arch: 'aarch64', format: 'Mach-O' },
    { platform: 'windows', arch: 'x86_64', format: 'PE' },
]);
const RELEASE_TARGETS = TARGETS.flatMap(target => ['cli', 'desktop'].map(mode => ({ ...target, mode })));
const RELEASE_PHP = '8.6';
const SCHEMA_VERSION = 3;
const MAC_APP = 'rcmaker-desktop.app/Contents';
const NOTE_NAMES = ['release-notes.en.md'];
const LEGACY_CHINESE_NOTE = 'release-notes.zh-CN.md';
const SUMMARY_NAME = 'release-manifest.json';
const CHECKSUM_NAME = 'SHA256SUMS';
const SHA256 = /^[a-f0-9]{64}$/;
const COMMIT = /^[a-f0-9]{40}$/;

/** Fail closed on a violated local or remote release contract. */
function requireThat(condition, message) {
    if (!condition) throw new Error(message);
}

/** Bound untrusted diagnostics and keep credentials/control characters out of CI logs. */
function diagnostic(value, token, limit = 1400) {
    return String(value).split(token).join('[redacted]')
        .replace(/[\x00-\x1f\x7f-\x9f]/g, ' ').replace(/\s+/g, ' ').trim().slice(0, limit);
}

/** Read only a small error-body prefix; never buffer an unbounded upstream failure. */
async function errorBody(response) {
    const chunks = [];
    const limit = 16384;
    let bytes = 0;
    if (response.body) {
        for await (const chunk of response.body) {
            const part = Buffer.from(chunk.subarray(0, limit - bytes));
            chunks.push(part);
            bytes += part.length;
            if (bytes === limit) break;
        }
    }
    return Buffer.concat(chunks).toString('utf8');
}

/** Parse SemVer tags without numeric rounding; return null for other release tags. */
function version(tag) {
    const match = /^v(0|[1-9]\d*)\.(0|[1-9]\d*)\.(0|[1-9]\d*)(?:-([0-9A-Za-z-]+(?:\.[0-9A-Za-z-]+)*))?(?:\+([0-9A-Za-z-]+(?:\.[0-9A-Za-z-]+)*))?$/.exec(tag);
    if (!match || (match[4] && match[4].split('.').some(value => /^\d+$/.test(value) && /^0\d/.test(value)))) return null;
    return { numbers: match.slice(1, 4).map(BigInt), prerelease: Boolean(match[4]) };
}

/** Validate CI input/API roots; remote-only cleanup does not require local build directories. */
function configuration(env, { remoteOnly = false } = {}) {
    const localKeys = remoteOnly ? [] : ['RELEASE_OUTPUT_DIR', 'RELEASE_NOTES_DIR'];
    for (const key of ['RELEASE_TAG', 'RELEASE_COMMIT', 'GITHUB_REPOSITORY', 'GITHUB_TOKEN', ...localKeys]) {
        requireThat(typeof env[key] === 'string' && env[key].length > 0 && !/[\x00-\x1f]/.test(env[key]), `Missing or invalid ${key}.`);
    }
    const parsedVersion = version(env.RELEASE_TAG);
    requireThat(parsedVersion !== null && env.RELEASE_TAG.length <= 180, 'RELEASE_TAG must be a vMAJOR.MINOR.PATCH SemVer tag.');
    requireThat(COMMIT.test(env.RELEASE_COMMIT), 'RELEASE_COMMIT must be a full lowercase Git SHA-1.');
    requireThat(/^[A-Za-z0-9_.-]+\/[A-Za-z0-9_.-]+$/.test(env.GITHUB_REPOSITORY)
        && !env.GITHUB_REPOSITORY.split('/').some(value => value === '.' || value === '..'), 'Invalid GITHUB_REPOSITORY.');
    for (const key of localKeys) {
        requireThat(path.isAbsolute(env[key]), `${key} must be an absolute directory.`);
    }
    const api = new URL(env.GITHUB_API_URL || 'https://api.github.com');
    const server = new URL(env.GITHUB_SERVER_URL || 'https://github.com');
    for (const value of [api, server]) {
        requireThat(value.protocol === 'https:' && !value.username && !value.password && !value.search && !value.hash, 'GitHub URLs must be HTTPS roots without credentials or query strings.');
    }
    const publicGitHub = api.origin === 'https://api.github.com' && api.pathname.replace(/\/$/, '') === '';
    if (publicGitHub) {
        requireThat(server.origin === 'https://github.com' && server.pathname.replace(/\/$/, '') === '', 'GitHub API/server roots do not match.');
    } else {
        requireThat(Boolean(env.GITHUB_API_URL) && Boolean(env.GITHUB_SERVER_URL)
            && api.origin === server.origin && api.pathname.replace(/\/$/, '') === '/api/v3'
            && server.pathname.replace(/\/$/, '') === '', 'Enterprise GitHub requires matching server origin and /api/v3 API root.');
    }
    const repositoryPath = env.GITHUB_REPOSITORY.split('/').map(encodeURIComponent).join('/');
    return {
        tag: env.RELEASE_TAG, commit: env.RELEASE_COMMIT, token: env.GITHUB_TOKEN,
        repository: env.GITHUB_REPOSITORY, outputDir: env.RELEASE_OUTPUT_DIR, notesDir: env.RELEASE_NOTES_DIR,
        apiRoot: api.href.replace(/\/$/, ''), apiOrigin: api.origin, apiPrefix: api.pathname.replace(/\/$/, ''),
        publicGitHub, repositoryPath, prerelease: parsedVersion.prerelease, version: parsedVersion,
    };
}

/** Produce exact public names; manifest file names themselves are CI-only inputs. */
function targetNames(tag, target) {
    const desktop = target.mode === 'desktop' ? '-desktop' : '';
    const stem = `${PRODUCT}-${tag}-${target.platform}${desktop}-${target.arch}`;
    return { manifest: `${stem}.manifest.json`, binary: stem + (target.platform === 'windows' ? '.exe' : ''), archive: stem + (target.platform === 'windows' ? '.zip' : '.tar.gz') };
}

/** Select the public archive and any standalone executable exposed by the manifest schema. */
function publicKinds(target, schemaVersion = SCHEMA_VERSION) {
    return target.mode === 'desktop' || (target.platform === 'windows' && schemaVersion >= 2)
        ? ['archive'] : ['binary', 'archive'];
}

/** Locate the exact executable entry in the archive for this delivery mode. */
function archiveExecutable(target) {
    if (target.mode === 'desktop' && target.platform === 'macos') return MAC_APP + '/MacOS/rcmaker-desktop';
    return PRODUCT + (target.mode === 'desktop' ? '-desktop' : '') + (target.platform === 'windows' ? '.exe' : '');
}

/** Read a small regular JSON file; symlinks cannot escape an artifact directory. */
async function jsonFile(file) {
    const stat = await fsp.lstat(file);
    requireThat(stat.isFile() && !stat.isSymbolicLink() && stat.size <= 5 * 1024 * 1024, `Invalid JSON input: ${path.basename(file)}.`);
    return JSON.parse(await fsp.readFile(file, 'utf8'));
}

/** Enumerate artifact files, rejecting duplicate names and all symlinks. */
async function inventory(directory) {
    const files = new Map();
    async function visit(current) {
        for (const entry of await fsp.readdir(current, { withFileTypes: true })) {
            requireThat(!entry.isSymbolicLink(), 'Release inputs cannot contain symlinks.');
            const file = path.join(current, entry.name);
            if (entry.isDirectory()) await visit(file);
            else if (entry.isFile()) {
                requireThat(!files.has(entry.name), `Duplicate artifact: ${entry.name}.`);
                files.set(entry.name, file);
            } else throw new Error('Release inputs must be regular files.');
        }
    }
    const stat = await fsp.lstat(directory);
    requireThat(stat.isDirectory() && !stat.isSymbolicLink(), 'Release input root must be a regular directory.');
    await visit(directory);
    return files;
}

/** Hash binary inputs in bounded memory and report exact bytes. */
async function fileRecord(file, name = path.basename(file)) {
    const stat = await fsp.lstat(file);
    requireThat(stat.isFile() && !stat.isSymbolicLink() && stat.size > 0 && Number.isSafeInteger(stat.size), `Invalid or empty artifact: ${name}.`);
    const hash = createHash('sha256');
    let bytes = 0;
    for await (const chunk of fs.createReadStream(file)) { hash.update(chunk); bytes += chunk.length; }
    requireThat(bytes === stat.size, `Artifact changed while reading: ${name}.`);
    return { name, sha256: hash.digest('hex'), bytes, path: file };
}

/** Verify 64-bit CPU, executable magic and type without running downloaded code. */
async function inspectBinary(file, target) {
    const handle = await fsp.open(file, 'r');
    try {
        const header = Buffer.alloc(64);
        requireThat((await handle.read(header, 0, 64, 0)).bytesRead === 64, 'Binary header is truncated.');
        let valid = false;
        if (target.platform === 'linux') {
            valid = header.subarray(0, 4).equals(Buffer.from([0x7f, 0x45, 0x4c, 0x46]))
                && header[4] === 2 && header[5] === 1 && [2, 3].includes(header.readUInt16LE(16))
                && header.readUInt16LE(18) === (target.arch === 'x86_64' ? 62 : 183);
        } else if (target.platform === 'macos') {
            const cpu = target.arch === 'x86_64' ? 0x01000007 : 0x0100000c;
            let machHeader = header;
            if (header.readUInt32BE(0) === 0xcafebabe && header.readUInt32BE(4) === 2 && header.readUInt32BE(8) === 7
                && header.readUInt32BE(28) === cpu) {
                const offset = header.readUInt32BE(36);
                const length = header.readUInt32BE(40);
                if (offset >= 48 && length >= 32 && offset + length <= (await handle.stat()).size) {
                    machHeader = await zipBytes(handle, offset, 32);
                }
            }
            valid = machHeader.readUInt32LE(0) === 0xfeedfacf && machHeader.readUInt32LE(4) === cpu
                && machHeader.readUInt32LE(12) === 2;
        } else {
            const offset = header.readUInt32LE(60);
            const size = (await handle.stat()).size;
            const length = target.mode === 'desktop' ? 94 : 26;
            if (header.subarray(0, 2).toString() === 'MZ' && offset >= 64 && offset <= size - length) {
                const pe = Buffer.alloc(length);
                valid = (await handle.read(pe, 0, length, offset)).bytesRead === length
                    && pe.subarray(0, 4).equals(Buffer.from('PE\0\0')) && pe.readUInt16LE(4) === 0x8664
                    && pe.readUInt16LE(24) === 0x20b && target.arch === 'x86_64'
                    && (target.mode !== 'desktop' || pe.readUInt16LE(92) === 2);
            }
        }
        requireThat(valid, `Binary format or CPU mismatch: ${target.platform}/${target.arch}.`);
    } finally { await handle.close(); }
}

/** Read a bounded ZIP metadata range, refusing truncated input. */
async function zipBytes(handle, position, length) {
    const bytes = Buffer.alloc(length);
    requireThat((await handle.read(bytes, 0, length, position)).bytesRead === length, 'Windows ZIP metadata is truncated.');
    return bytes;
}

/**
 * Locate the executable in the builder's flat, single-disk ZIP, using the central
 * directory so data descriptors also work. ZIP64 is unnecessary below the release
 * asset's 2 GiB limit. Reject duplicate/extra entries and encrypted ZIP members.
 */
async function windowsZipEntry(file, manifest, target) {
    const handle = await fsp.open(file, 'r');
    try {
        const size = (await handle.stat()).size;
        const tail = await zipBytes(handle, Math.max(0, size - 65557), Math.min(size, 65557));
        let end = -1;
        for (let offset = tail.length - 22; offset >= 0; offset--) {
            if (tail.readUInt32LE(offset) === 0x06054b50 && offset + 22 + tail.readUInt16LE(offset + 20) === tail.length) { end = offset; break; }
        }
        requireThat(end >= 0, 'Windows ZIP has no valid end record.');
        const count = tail.readUInt16LE(end + 10);
        const directorySize = tail.readUInt32LE(end + 12);
        const directoryOffset = tail.readUInt32LE(end + 16);
        requireThat(tail.readUInt16LE(end + 4) === 0 && tail.readUInt16LE(end + 6) === 0
            && tail.readUInt16LE(end + 8) === count && count === manifest.archive_entries.length
            && directorySize <= 65536 && directoryOffset + directorySize === size - tail.length + end,
        'Windows ZIP directory does not match the builder inventory.');
        const directory = await zipBytes(handle, directoryOffset, directorySize);
        const names = new Set();
        let cursor = 0;
        let binary;
        for (let index = 0; index < count; index++) {
            requireThat(cursor + 46 <= directory.length && directory.readUInt32LE(cursor) === 0x02014b50, 'Invalid Windows ZIP entry.');
            const nameLength = directory.readUInt16LE(cursor + 28);
            const next = cursor + 46 + nameLength + directory.readUInt16LE(cursor + 30) + directory.readUInt16LE(cursor + 32);
            requireThat(next <= directory.length, 'Windows ZIP entry is truncated.');
            const name = directory.subarray(cursor + 46, cursor + 46 + nameLength).toString('utf8');
            const flags = directory.readUInt16LE(cursor + 8);
            const method = directory.readUInt16LE(cursor + 10);
            requireThat(manifest.archive_entries.includes(name) && !names.has(name)
                && (flags & ~0x080e) === 0 && [0, 8].includes(method)
                && directory.readUInt16LE(cursor + 34) === 0, 'Unexpected, duplicate or encrypted Windows ZIP entry.');
            names.add(name);
            if (name === archiveExecutable(target)) {
                const compressed = directory.readUInt32LE(cursor + 20);
                const bytes = directory.readUInt32LE(cursor + 24);
                const offset = directory.readUInt32LE(cursor + 42);
                requireThat(bytes === manifest.binary.bytes && bytes < 2 ** 31 && compressed > 0 && offset + 30 <= directoryOffset,
                    'Windows ZIP executable size does not match its proof.');
                const local = await zipBytes(handle, offset, 30);
                requireThat(local.readUInt32LE(0) === 0x04034b50 && local.readUInt16LE(6) === flags
                    && local.readUInt16LE(8) === method && local.readUInt16LE(26) === nameLength, 'Windows ZIP local header disagrees with its directory.');
                const localName = await zipBytes(handle, offset + 30, nameLength);
                const start = offset + 30 + nameLength + local.readUInt16LE(28);
                requireThat(localName.toString('utf8') === name && start + compressed <= directoryOffset,
                    'Windows ZIP executable range is invalid.');
                binary = { start, compressed, method };
            }
            cursor = next;
        }
        requireThat(cursor === directory.length && binary, 'Windows ZIP executable is missing.');
        return binary;
    } finally { await handle.close(); }
}

/** Stream the ZIP-contained EXE to private staging; verify its hash, bytes and PE/CPU without executing it. */
async function inspectWindowsArchive(file, manifest, outputDir, target) {
    const entry = await windowsZipEntry(file, manifest, target);
    const staging = await fsp.mkdtemp(path.join(outputDir, '.verify-windows-'));
    try {
        const binaryFile = path.join(staging, 'payload.bin');
        const hash = createHash('sha256');
        let bytes = 0;
        const proof = new Transform({ transform(chunk, encoding, callback) {
            bytes += chunk.length;
            if (bytes > manifest.binary.bytes) { callback(new Error('Windows ZIP executable exceeds its declared size.')); return; }
            hash.update(chunk);
            callback(null, chunk);
        } });
        const input = fs.createReadStream(file, { start: entry.start, end: entry.start + entry.compressed - 1 });
        const stages = [input, ...(entry.method === 8 ? [createInflateRaw()] : []), proof, fs.createWriteStream(binaryFile, { flags: 'wx' })];
        await pipeline(...stages);
        requireThat(bytes === manifest.binary.bytes && hash.digest('hex') === manifest.binary.sha256, 'Windows ZIP executable hash or bytes mismatch.');
        await inspectBinary(binaryFile, target);
    } finally { await fsp.rm(staging, { recursive: true, force: true }); }
}

/** Validate the builder's per-target identity and protected-payload assertions. */
function validateTarget(manifest, config, target, schemaVersion = SCHEMA_VERSION) {
    const names = targetNames(config.tag, target);
    const php = schemaVersion >= 3 ? RELEASE_PHP : '8.5';
    requireThat(manifest && manifest.tag === config.tag && manifest.commit === config.commit
        && manifest.php === php && manifest.encrypted === true
        && (schemaVersion < 3 || manifest.mode === target.mode)
        && manifest.platform === target.platform && manifest.arch === target.arch && manifest.format === target.format,
    `Invalid target metadata: ${target.platform}/${target.arch}/${target.mode || 'cli'}.`);
    const host = typeof manifest.host_php === 'string' && /^(\d+)\.(\d+)\.(\d+)/.exec(manifest.host_php);
    const supportedHost = host && (schemaVersion < 3 ? host[1] === '8' && host[2] === '5'
        : Number(host[1]) * 10000 + Number(host[2]) * 100 + Number(host[3]) >= 80512);
    requireThat(supportedHost
        && manifest.payload && Number.isSafeInteger(manifest.payload.files) && manifest.payload.files > 0
        && Number.isSafeInteger(manifest.payload.php_files) && manifest.payload.php_files > 0
        && manifest.payload.php_files <= manifest.payload.files && manifest.payload.signature === 'SHA-256', 'Missing protected PHP payload evidence.');
    const requiredEntries = [archiveExecutable(target), 'LICENSE', 'NOTICE', 'THIRD_PARTY_NOTICES'];
    if (target.mode === 'desktop' && target.platform === 'macos') {
        requiredEntries.push(MAC_APP + '/Info.plist', MAC_APP + '/Resources/rcmaker.icns', MAC_APP + '/_CodeSignature/CodeResources');
    }
    const allowedEntries = [...requiredEntries, '.env.example'];
    requireThat(Array.isArray(manifest.archive_entries) && new Set(manifest.archive_entries).size === manifest.archive_entries.length
        && requiredEntries.every(name => manifest.archive_entries.includes(name))
        && manifest.archive_entries.every(name => allowedEntries.includes(name)), 'Invalid archive entry inventory.');
    for (const kind of ['binary', 'archive']) {
        const record = manifest[kind];
        requireThat(record && record.name === names[kind] && SHA256.test(record.sha256)
            && Number.isSafeInteger(record.bytes) && record.bytes > 0, `Invalid ${kind} record for ${target.platform}/${target.arch}.`);
    }
}

/** Strip local paths from public immutable file records. */
function publicRecord(record) {
    return { name: record.name, sha256: record.sha256, bytes: record.bytes };
}

/** Canonical SHA256SUMS covers payloads and the summary, avoiding self-reference. */
function checksumText(records) {
    return [...records].sort((left, right) => left.name.localeCompare(right.name, 'en')).map(record => `${record.sha256}  ${record.name}\n`).join('');
}

/** Include the ZIP-contained Windows EXE hash so existing one-click installers still verify extracted bytes. */
function checksumRecords(summary, records) {
    return summary.schema_version >= 2
        ? [...records, ...summary.targets.filter(target => target.platform === 'windows').map(target => target.binary)]
        : records;
}

/** Validate every CLI and desktop build before any remote mutation and write the combined proofs. */
async function localRelease(config) {
    const notes = await inventory(config.notesDir);
    requireThat(notes.has('release-metadata.json'), 'Missing release-metadata.json.');
    const metadata = await jsonFile(notes.get('release-metadata.json'));
    requireThat(metadata.tag === config.tag && metadata.commit === config.commit && metadata.prerelease === config.prerelease
        && (metadata.previous_tag === null || (typeof metadata.previous_tag === 'string' && version(metadata.previous_tag))), 'Release notes metadata does not match the planned tag/commit/prerelease.');
    const files = await inventory(config.outputDir);
    const records = [];
    const targets = [];
    const expectedManifests = new Set(RELEASE_TARGETS.map(target => targetNames(config.tag, target).manifest));
    requireThat([...files.keys()].filter(name => name.endsWith('.manifest.json')).every(name => expectedManifests.has(name)), 'Unexpected target manifest.');
    for (const target of RELEASE_TARGETS) {
        const names = targetNames(config.tag, target);
        requireThat(files.has(names.manifest), `Missing target manifest: ${names.manifest}.`);
        const manifest = await jsonFile(files.get(names.manifest));
        validateTarget(manifest, config, target);
        const publicAssets = publicKinds(target);
        for (const kind of target.platform === 'windows' ? ['archive'] : ['binary', 'archive']) {
            requireThat(files.has(names[kind]), `Missing ${kind}: ${names[kind]}.`);
            const record = await fileRecord(files.get(names[kind]));
            requireThat(record.sha256 === manifest[kind].sha256 && record.bytes === manifest[kind].bytes, `Hash or bytes mismatch: ${record.name}.`);
            if (publicAssets.includes(kind)) records.push(record);
        }
        if (target.platform === 'windows') await inspectWindowsArchive(files.get(names.archive), manifest, config.outputDir, target);
        else await inspectBinary(files.get(names.binary), target);
        targets.push(manifest);
    }
    for (const name of NOTE_NAMES) {
        requireThat(notes.has(name), `Missing ${name}.`);
        records.push(await fileRecord(notes.get(name)));
    }
    const summary = {
        schema_version: SCHEMA_VERSION, tag: config.tag, commit: config.commit, previous_tag: metadata.previous_tag,
        prerelease: config.prerelease, php: RELEASE_PHP, encrypted: true, targets,
        assets: records.map(publicRecord).sort((left, right) => left.name.localeCompare(right.name, 'en')),
    };
    await fsp.writeFile(path.join(config.outputDir, SUMMARY_NAME), JSON.stringify(summary, null, 2) + '\n');
    records.push(await fileRecord(path.join(config.outputDir, SUMMARY_NAME)));
    await fsp.writeFile(path.join(config.outputDir, CHECKSUM_NAME), checksumText(checksumRecords(summary, records)));
    records.push(await fileRecord(path.join(config.outputDir, CHECKSUM_NAME)));
    const body = await fsp.readFile(notes.get(NOTE_NAMES[0]), 'utf8');
    requireThat(body.trim().length > 0 && !/\p{Script=Han}/u.test(body), 'Release notes must contain English Markdown without Chinese text.');
    requireThat(Buffer.byteLength(body) <= 125000, 'Release notes exceed the GitHub release body limit.');
    return { metadata, records, body };
}

/** Repository-scoped REST client: tokens never follow redirects or untrusted response URLs. */
class GitHub {
    /** Accept injectable transport/delay only for offline tests. */
    constructor(config, fetchImpl, sleep, log = () => {}) {
        this.config = config;
        this.fetch = fetchImpl;
        this.sleep = sleep;
        this.log = log;
        this.base = `${config.apiRoot}/repos/${config.repositoryPath}`;
    }

    /** Preserve API causes/request IDs without logging tokens or arbitrary large responses. */
    async failure(response, method, endpoint) {
        let detail = '';
        try {
            const text = await errorBody(response);
            try {
                const data = JSON.parse(text);
                const parts = [typeof data?.message === 'string' ? data.message : ''];
                if (Array.isArray(data?.errors)) {
                    for (const entry of data.errors.slice(0, 5)) {
                        if (typeof entry === 'string') parts.push(entry);
                        else if (entry && typeof entry === 'object') {
                            parts.push(['resource', 'field', 'code', 'message']
                                .filter(key => typeof entry[key] === 'string').map(key => entry[key]).join(': '));
                        }
                    }
                }
                detail = parts.filter(Boolean).join('; ');
            } catch { detail = text; }
        } catch { /* The HTTP status/request ID remain useful if reading the body fails. */ }
        const route = endpoint.startsWith('/') ? endpoint.split('?')[0] : new URL(endpoint).pathname;
        const cause = diagnostic(detail, this.config.token);
        const requestId = diagnostic(response.headers.get('x-github-request-id') || '', this.config.token, 192);
        const retryAfter = response.headers.get('retry-after');
        const retryAfterMs = retryAfter === null ? 0 : /^\d+$/.test(retryAfter)
            ? Number(retryAfter) * 1000 : Math.max(0, Date.parse(retryAfter) - Date.now());
        return Object.assign(new Error(`GitHub ${method} ${diagnostic(route, this.config.token, 240)} failed with HTTP ${response.status}${cause ? ': ' + cause : '.'}${requestId ? ' [request-id: ' + requestId + ']' : ''}`),
            { status: response.status, retryable: response.status >= 500 && response.status < 600, retryAfterMs });
    }

    /** Retry safe reads/deletes on bounded rate limits or transient upstream failures. */
    async request(endpoint, { method = 'GET', body, accept = 'application/vnd.github+json', allow404 = false, upload = false, contentType, contentLength } = {}) {
        const url = upload ? new URL(endpoint) : new URL(this.base + endpoint);
        const config = this.config;
        if (upload) {
            const publicPath = `/repos/${config.repositoryPath}/releases/`;
            const enterprisePaths = [`${config.apiPrefix}${publicPath}`, `/api/uploads${publicPath}`];
            requireThat(url.protocol === 'https:' && !url.username && !url.password && !url.hash
                && (config.publicGitHub ? url.origin === 'https://uploads.github.com' && url.pathname.startsWith(publicPath)
                    : url.origin === config.apiOrigin && enterprisePaths.some(prefix => url.pathname.startsWith(prefix)))
                && /\/releases\/\d+\/assets$/.test(url.pathname), 'Refusing an untrusted release upload URL.');
        } else {
            requireThat(url.origin === config.apiOrigin && url.pathname.startsWith(new URL(this.base).pathname + '/'), 'Refusing a request outside this repository API.');
        }
        const retrySafe = method === 'GET' || method === 'DELETE';
        for (let attempt = 0; ; attempt++) {
            let response;
            let payload;
            try {
                const headers = { Accept: accept, Authorization: `Bearer ${config.token}`, 'X-GitHub-Api-Version': '2022-11-28' };
                if (body !== undefined) headers['Content-Type'] = contentType || 'application/json';
                if (contentLength !== undefined) headers['Content-Length'] = String(contentLength);
                payload = typeof body === 'function' ? body() : body === undefined ? undefined : JSON.stringify(body);
                response = await this.fetch(url.href, { method, headers, body: payload, redirect: 'manual', signal: AbortSignal.timeout(120000), ...(upload ? { duplex: 'half' } : {}) });
            } catch (error) {
                if (upload && typeof payload?.destroy === 'function') payload.destroy();
                if (retrySafe && attempt < 3) { await this.sleep(Math.min(1000 * 2 ** attempt, 10000)); continue; }
                const cause = diagnostic([error?.name, error?.cause?.code || error?.code, error?.message].filter(Boolean).join(': '), config.token, 900);
                throw Object.assign(new Error(`GitHub ${method} request failed; remote outcome may be unknown.${cause ? ' ' + cause : ''}`),
                    { retryable: true, retryAfterMs: 0 });
            }
            if (retrySafe && (response.status === 429 || response.status >= 500 || (response.status === 403 && response.headers.get('x-ratelimit-remaining') === '0')) && attempt < 3) {
                const retryAfter = Number(response.headers.get('retry-after'));
                await this.sleep(Math.min(Math.max(Number.isFinite(retryAfter) ? retryAfter * 1000 : 0, 1000 * 2 ** attempt), 10000));
                continue;
            }
            if (allow404 && response.status === 404) return null;
            if (accept === 'application/octet-stream' && [301, 302, 303, 307, 308].includes(response.status)) return response;
            if (!response.ok) throw await this.failure(response, method, endpoint);
            return response;
        }
    }

    /** Request small JSON API metadata under the known repository. */
    async json(endpoint, options) {
        const response = await this.request(endpoint, options);
        return response === null ? null : response.json();
    }

    /** Collect complete snapshots before deletion; Actions lists use a named array envelope. */
    async list(endpoint, field = null) {
        const values = [];
        for (let page = 1; page <= 100; page++) {
            const data = await this.json(`${endpoint}?per_page=100&page=${page}`);
            const chunk = field === null ? data : data?.[field];
            requireThat(Array.isArray(chunk), 'Invalid GitHub list response.');
            values.push(...chunk);
            if (chunk.length < 100) return values;
        }
        throw new Error('GitHub pagination exceeded its safety bound.');
    }

    /** Get published tags directly, then find drafts through authenticated release listing. */
    async findRelease() {
        const found = await this.json(`/releases/tags/${encodeURIComponent(this.config.tag)}`, { allow404: true });
        if (found) return found;
        const matches = (await this.list('/releases')).filter(release => release.tag_name === this.config.tag);
        requireThat(matches.length <= 1, 'Multiple releases exist for the same tag.');
        return matches[0] || null;
    }

    /** Dereference annotated tags until the exact commit is known; detect loops/type changes. */
    async verifyTag() {
        const reference = await this.json(`/git/ref/tags/${encodeURIComponent(this.config.tag)}`);
        let object = reference.object;
        const seen = new Set();
        for (let depth = 0; depth < 16; depth++) {
            requireThat(object && COMMIT.test(object.sha), 'Invalid remote tag object.');
            if (object.type === 'commit') {
                requireThat(object.sha === this.config.commit, 'Remote tag commit differs from the planned release commit.');
                return;
            }
            requireThat(object.type === 'tag' && !seen.has(object.sha), 'Remote tag cannot be dereferenced to a commit.');
            seen.add(object.sha);
            object = (await this.json(`/git/tags/${object.sha}`)).object;
        }
        throw new Error('Annotated tag nesting exceeded its safety bound.');
    }

    /** Validate API-supplied object IDs before constructing an authenticated asset route. */
    id(value) {
        requireThat(Number.isSafeInteger(value) && value > 0, 'Invalid GitHub object ID.');
        return value;
    }

    /** Hash an asset, using a digest when available or an authenticated API download otherwise. */
    async assetHash(asset) {
        if (typeof asset.digest === 'string' && /^sha256:[a-f0-9]{64}$/.test(asset.digest)) return asset.digest.slice(7);
        return (await this.download(asset, false)).sha256;
    }

    /** Stream asset bytes; signed storage redirects are HTTPS and never receive the token. */
    async download(asset, retain = true) {
        let response = await this.request(`/releases/assets/${this.id(asset.id)}`, { accept: 'application/octet-stream' });
        for (let redirects = 0; [301, 302, 303, 307, 308].includes(response.status); redirects++) {
            requireThat(redirects < 5, 'Too many asset download redirects.');
            const location = response.headers.get('location');
            requireThat(location, 'Asset redirect has no location.');
            const url = new URL(location);
            requireThat(url.protocol === 'https:' && !url.username && !url.password, 'Refusing an unsafe asset download redirect.');
            response = await this.fetch(url.href, { headers: { Accept: 'application/octet-stream' }, redirect: 'manual', signal: AbortSignal.timeout(120000) });
        }
        requireThat(response.ok && response.body, 'Asset download failed.');
        const hash = createHash('sha256');
        const chunks = [];
        let bytes = 0;
        for await (const chunk of response.body) {
            bytes += chunk.length;
            requireThat(!retain || bytes <= 5 * 1024 * 1024, 'Release proof exceeds its size limit.');
            hash.update(chunk);
            if (retain) chunks.push(Buffer.from(chunk));
        }
        requireThat(bytes === asset.size, `Downloaded asset bytes mismatch: ${asset.name}.`);
        return { bytes, sha256: hash.digest('hex'), data: retain ? Buffer.concat(chunks) : undefined };
    }

    /** Refuse mutations once a release has become published, including during concurrent reruns. */
    async draft(releaseId) {
        const release = await this.json(`/releases/${this.id(releaseId)}`);
        requireThat(release.tag_name === this.config.tag && release.draft === true, 'Release is already published; refusing to change its assets.');
        return release;
    }

    /** Require uploaded state, size and digest/download proof for every public asset. */
    async verifyAssets(assets, records) {
        requireThat(assets.length === records.length && new Set(assets.map(asset => asset.name)).size === records.length, 'Release asset inventory is incomplete or duplicated.');
        const byName = new Map(assets.map(asset => [asset.name, asset]));
        for (const record of records) {
            const asset = byName.get(record.name);
            requireThat(asset && asset.state === 'uploaded' && asset.size === record.bytes, `Release asset missing or has wrong size: ${record.name}.`);
            requireThat(await this.assetHash(asset) === record.sha256, `Release asset hash mismatch: ${record.name}.`);
        }
    }

    /** Verify existing public artifacts against their own proof, never a new random encryption. */
    async verifyPublished(release) {
        requireThat(release.tag_name === this.config.tag && release.draft === false && release.prerelease === this.config.prerelease, 'Published release identity does not match.');
        await this.verifyTag();
        const assets = await this.list(`/releases/${this.id(release.id)}/assets`);
        const summaries = assets.filter(asset => asset.name === SUMMARY_NAME);
        const checksums = assets.filter(asset => asset.name === CHECKSUM_NAME);
        requireThat(summaries.length === 1 && checksums.length === 1, 'Published release lacks its immutable release proofs.');
        const proof = await this.download(summaries[0]);
        const summary = JSON.parse(proof.data.toString('utf8'));
        const schema = summary.schema_version;
        const expectedTargets = schema === SCHEMA_VERSION ? RELEASE_TARGETS : TARGETS;
        const php = schema === SCHEMA_VERSION ? RELEASE_PHP : '8.5';
        requireThat([1, 2, SCHEMA_VERSION].includes(schema) && summary.tag === this.config.tag && summary.commit === this.config.commit
            && summary.prerelease === this.config.prerelease && summary.php === php && summary.encrypted === true
            && Array.isArray(summary.targets) && summary.targets.length === expectedTargets.length, 'Published release manifest identity is inconsistent.');
        for (const target of expectedTargets) {
            const matches = summary.targets.filter(value => value.platform === target.platform && value.arch === target.arch
                && (schema < 3 || value.mode === target.mode));
            requireThat(matches.length === 1, 'Published release target inventory is incomplete.');
            validateTarget(matches[0], this.config, target, schema);
        }
        // Old public releases keep their original bilingual proofs on reruns. New
        // releases only upload English notes; never rewrite immutable old assets.
        const legacyNotes = schema < 3 && Array.isArray(summary.assets) && summary.assets.some(record => record.name === LEGACY_CHINESE_NOTE)
            ? [LEGACY_CHINESE_NOTE] : [];
        const expected = new Set([...expectedTargets.flatMap(target => {
            const names = targetNames(this.config.tag, target);
            return publicKinds(target, summary.schema_version).map(kind => names[kind]);
        }), ...NOTE_NAMES, ...legacyNotes]);
        requireThat(Array.isArray(summary.assets) && summary.assets.length === expected.size
            && new Set(summary.assets.map(record => record.name)).size === expected.size, 'Published release manifest asset inventory is incomplete.');
        for (const record of summary.assets) {
            requireThat(expected.has(record.name) && SHA256.test(record.sha256) && Number.isSafeInteger(record.bytes) && record.bytes > 0, 'Invalid published asset proof.');
        }
        for (const target of summary.targets) {
            for (const kind of publicKinds(target, summary.schema_version)) {
                const record = summary.assets.find(value => value.name === target[kind].name);
                requireThat(record && record.bytes === target[kind].bytes && record.sha256 === target[kind].sha256, 'Published target and asset proofs disagree.');
            }
        }
        const records = [...summary.assets, { name: SUMMARY_NAME, bytes: proof.bytes, sha256: proof.sha256 }];
        const checksumProof = await this.download(checksums[0]);
        requireThat(checksumProof.data.toString('utf8') === checksumText(checksumRecords(summary, records)), 'Published checksum inventory differs from its manifest.');
        records.push({ name: CHECKSUM_NAME, bytes: checksumProof.bytes, sha256: checksumProof.sha256 });
        await this.verifyAssets(assets, records);
    }

    /** Preserve a newer stable release's latest designation; prereleases never become latest. */
    async latestPolicy() {
        if (this.config.prerelease) return 'false';
        const latest = await this.json('/releases/latest', { allow404: true });
        if (!latest || latest.tag_name === this.config.tag) return 'legacy';
        const previous = version(latest.tag_name);
        if (!previous || previous.prerelease) return 'false';
        for (let index = 0; index < 3; index++) {
            if (this.config.version.numbers[index] < previous.numbers[index]) return 'false';
            if (this.config.version.numbers[index] > previous.numbers[index]) return 'legacy';
        }
        return 'false';
    }

    /**
     * Reconcile each upload before a bounded retry of transport/5xx failures.
     * Reuse verified bytes, remove only a confirmed empty 502 starter in this draft,
     * and never retry permission, identity, duplicate or checksum failures.
     */
    async upload(release, record) {
        let failure;
        const endpointPath = `/releases/${this.id(release.id)}/assets`;
        const failed = () => new Error(`Upload failed without a complete asset: ${record.name}.${failure ? ' ' + diagnostic(failure.message, this.config.token, 2200) : ''}`);
        for (let attempt = 0; attempt < 4; attempt++) {
            const current = await this.draft(release.id);
            if (attempt > 0) {
                await this.verifyTag();
                const matches = (await this.list(endpointPath)).filter(asset => asset.name === record.name);
                requireThat(matches.length <= 1, `Upload produced duplicate assets: ${record.name}.`);
                if (matches[0]?.state === 'uploaded') { await this.verifyAssets(matches, [record]); return; }
                if (matches.length) {
                    // GitHub documents an empty "starter" left by an upstream 502 as safe to delete.
                    // A transport timeout alone does not prove an in-progress upload is abandoned.
                    if (failure?.status !== 502 || matches[0].state !== 'starter' || matches[0].size !== 0) throw failed();
                    await this.draft(release.id);
                    await this.request(`/releases/assets/${this.id(matches[0].id)}`, { method: 'DELETE', allow404: true });
                }
            }
            requireThat(typeof current.upload_url === 'string', 'Draft has no upload endpoint.');
            const endpoint = new URL(current.upload_url.replace(/\{.*\}$/, ''));
            requireThat(endpoint.pathname.endsWith(`/releases/${this.id(release.id)}/assets`), 'Upload endpoint does not match this release ID.');
            endpoint.searchParams.set('name', record.name);
            failure = null;
            try {
                const response = await this.request(endpoint.href, { method: 'POST', upload: true, contentType: 'application/octet-stream', contentLength: record.bytes, body: () => fs.createReadStream(record.path) });
                await response.body?.cancel();
            } catch (error) { failure = error; }
            // A lost acknowledgement or delayed asset listing must not cause a duplicate POST.
            // Rate/permission rejections are reported immediately, without further polling.
            if (failure && [401, 403, 429].includes(failure.status)) throw failed();
            if (failure?.retryable) {
                // Respect Retry-After before even the reconciliation reads, not only before a new POST.
                if (!Number.isFinite(failure.retryAfterMs) || failure.retryAfterMs > 180000) throw failed();
                if (failure.retryAfterMs > 0) await this.sleep(failure.retryAfterMs);
            }
            const observations = failure && !failure.retryable ? 1 : 3;
            for (let observation = 0; observation < observations; observation++) {
                if (observation > 0) await this.sleep(2000 * observation);
                const matches = (await this.list(endpointPath)).filter(asset => asset.name === record.name);
                requireThat(matches.length <= 1, `Upload produced duplicate assets: ${record.name}.`);
                if (matches[0]?.state === 'uploaded') { await this.verifyAssets(matches, [record]); return; }
            }
            if (!failure?.retryable || attempt === 3) throw failed();
            const delay = 5000 * 2 ** attempt;
            this.log(`Retrying draft asset ${record.name} after reconciliation (${attempt + 2}/4) in ${delay / 1000}s. ${diagnostic(failure.message, this.config.token, 1900)}`);
            await this.sleep(delay);
        }
    }
}

/**
 * Publish one complete CLI and desktop release. Options inject an offline fetch/delay/logger.
 * Throws on incomplete input or remote proof failure; every failed upload stays a draft.
 * Returns {status, tag, releaseId}; a public rerun only verifies existing immutable bytes.
 */
async function run({ env = process.env, fetch: fetchImpl = globalThis.fetch, sleep = milliseconds => new Promise(resolve => setTimeout(resolve, milliseconds)), log = console.log } = {}) {
    const config = configuration(env);
    const github = new GitHub(config, fetchImpl, sleep, log);
    // Validate every matrix artifact even on reruns: a broken workflow must fail closed.
    const local = await localRelease(config);
    await github.verifyTag();
    let release = await github.findRelease();
    if (release && release.draft === false) {
        await github.verifyPublished(release);
        log(`Release ${config.tag} already published; all existing assets verified.`);
        return { status: 'already-published', tag: config.tag, releaseId: release.id };
    }
    if (!release) {
        try {
            // verifyTag already proved the existing tag; no target commit (or workflow-write permission) is needed.
            release = await github.json('/releases', { method: 'POST', body: { tag_name: config.tag, name: config.tag, body: local.body, draft: true, prerelease: config.prerelease } });
        } catch (createError) {
            // Creation POST is never blindly repeated: an interrupted response can still create a draft.
            const cause = diagnostic(createError.message, config.token, 1900);
            try { release = await github.findRelease(); }
            catch (recoveryError) {
                throw new Error(`Release creation failed. ${cause} Recovery check failed. ${diagnostic(recoveryError.message, config.token, 1900)}`);
            }
            requireThat(release, `Release creation failed and no recoverable draft exists. ${cause}`);
        }
        if (release.draft === false) {
            await github.verifyPublished(release);
            return { status: 'already-published', tag: config.tag, releaseId: release.id };
        }
    }
    await github.draft(release.id);
    let assets = await github.list(`/releases/${github.id(release.id)}/assets`);
    const expected = new Map(local.records.map(record => [record.name, record]));
    const nameCounts = new Map();
    for (const asset of assets) nameCounts.set(asset.name, (nameCounts.get(asset.name) || 0) + 1);
    for (const asset of assets) {
        const record = expected.get(asset.name);
        let matches = false;
        if (record && nameCounts.get(asset.name) === 1) {
            try { await github.verifyAssets([asset], [record]); matches = true; } catch { /* A draft's stale/partial file can be safely replaced. */ }
        }
        if (!matches) {
            await github.draft(release.id);
            await github.request(`/releases/assets/${github.id(asset.id)}`, { method: 'DELETE' });
        }
    }
    assets = await github.list(`/releases/${github.id(release.id)}/assets`);
    const present = new Set(assets.map(asset => asset.name));
    for (const record of local.records) if (!present.has(record.name)) await github.upload(release, record);
    await github.verifyAssets(await github.list(`/releases/${github.id(release.id)}/assets`), local.records);
    const makeLatest = await github.latestPolicy();
    await github.draft(release.id);
    await github.verifyTag();
    const releaseId = github.id(release.id);
    try {
        release = await github.json(`/releases/${releaseId}`, { method: 'PATCH', body: { tag_name: config.tag, name: config.tag, body: local.body, draft: false, prerelease: config.prerelease, make_latest: makeLatest } });
        requireThat(release.draft === false, 'GitHub did not publish the completed draft.');
    } catch {
        release = await github.json(`/releases/${releaseId}`);
        requireThat(release.draft === false, 'Publication failed; the verified assets remain in a draft.');
    }
    await github.verifyPublished(release);
    log(`Release ${config.tag} published with all ${local.records.length} verified assets.`);
    return { status: 'published', tag: config.tag, releaseId: release.id };
}

module.exports = { run, configuration, GitHub, targetNames, archiveExecutable, TARGETS, RELEASE_TARGETS,
    RELEASE_PHP, NOTE_NAMES, checksumText };

if (require.main === module) {
    run().catch(error => { console.error(`Release publication failed: ${error.message}`); process.exitCode = 1; });
}
