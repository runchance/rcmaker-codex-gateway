'use strict';

const fs = require('node:fs');
const path = require('node:path');
const { execFileSync } = require('node:child_process');
const { createHash } = require('node:crypto');
const { targetNames, archiveExecutable, RELEASE_PHP } = require('./publish-release.cjs');

/** Execute only early metadata queries; this must never start the gateway or initialize a profile. */
function smokeBinary({ outputDir, tag, commit, platform, arch, mode = 'cli', execute = execFileSync }) {
  const target = { platform, arch, mode };
  const names = targetNames(tag, target);
  const manifest = JSON.parse(fs.readFileSync(path.join(outputDir, names.manifest), 'utf8'));
  const identity = { tag, commit, platform, arch, mode, php: RELEASE_PHP, encrypted: true };
  for (const [key, expected] of Object.entries(identity)) {
    if (manifest[key] !== expected) throw new Error(`Build manifest mismatch: ${key}`);
  }
  if (manifest.binary.name !== names.binary) throw new Error('Unexpected native binary filename');
  const options = { encoding: 'utf8', timeout: 30000, maxBuffer: 1024 * 1024, windowsHide: true };
  const bundleDirectory = platform === 'macos' && mode === 'desktop' ? fs.mkdtempSync(path.join(outputDir, '.macos-smoke-')) : null;
  let info;
  try {
    let binary = path.resolve(outputDir, names.binary);
    if (bundleDirectory !== null) {
      const executable = archiveExecutable(target);
      const bundleName = executable.split('/')[0];
      const appEntries = [executable, `${bundleName}/Contents/Info.plist`, `${bundleName}/Contents/Resources/rcmaker.icns`,
        `${bundleName}/Contents/_CodeSignature/CodeResources`];
      execFileSync('tar', ['-xzf', path.resolve(outputDir, names.archive), '-C', bundleDirectory, ...appEntries], options);
      execFileSync('codesign', ['--verify', '--deep', '--strict', path.resolve(bundleDirectory, bundleName)], options);
      binary = path.resolve(bundleDirectory, executable);
      if (createHash('sha256').update(fs.readFileSync(binary)).digest('hex') !== manifest.binary.sha256) {
        throw new Error('The packaged macOS app executable does not match the build manifest');
      }
    }
    const version = execute(binary, ['--version'], options).trim();
    if (version !== `RCMAKER AI Gateway ${tag}`) throw new Error('Encrypted version query did not return the release tag');
    info = JSON.parse(execute(binary, ['--build-info'], options));
  } finally {
    if (bundleDirectory !== null) fs.rmSync(bundleDirectory, { recursive: true, force: true });
  }
  for (const [key, expected] of Object.entries(identity)) {
    if (info[key] !== expected) throw new Error(`Executed package identity mismatch: ${key}`);
  }
  const runtime = info.runtime || {};
  const targetOs = { windows: 'Windows', linux: 'Linux', macos: 'Darwin' }[platform];
  const runtimeArch = String(runtime.arch).toLowerCase();
  const canonicalArch = ['amd64', 'x64', 'x86_64', 'x86-64'].includes(runtimeArch) ? 'x86_64'
    : ['arm64', 'aarch64', 'armv8', 'armv8l'].includes(runtimeArch) ? 'aarch64' : runtimeArch;
  if (typeof runtime.php !== 'string' || !runtime.php.startsWith(RELEASE_PHP + '.') ||
    runtime.os !== targetOs || canonicalArch !== arch || runtime.sapi !== 'micro') {
    throw new Error('Packaged PHP / OS / architecture / Micro runtime differs from the target');
  }
  if (runtime.memory_limit !== '-1') throw new Error('Packaged PHP must start with memory_limit=-1');
  const required = ['curl', 'openssl', 'pdo_sqlite', 'sqlite3', 'mbstring', 'sockets', 'zip', 'phar', 'sodium', 'rcmakerbeast'];
  if (mode === 'desktop') {
    required.push('rcdesktop');
    if (info.desktop?.app !== 'console' || !/^http:\/\/127\.0\.0\.1:\d{1,5}\/$/.test(info.desktop?.url || '')) {
      throw new Error('Packaged desktop does not select the loopback console');
    }
  }
  if (platform !== 'windows') required.push('pcntl', 'posix');
  for (const extension of required) {
    if (runtime.extensions?.[extension] !== true) throw new Error(`Missing packaged extension: ${extension}`);
  }
  return { tag, commit, platform, arch, mode, passed: true, runtime };
}

module.exports = { smokeBinary };

if (require.main === module) {
  const report = smokeBinary({ outputDir: process.env.RELEASE_OUTPUT_DIR, tag: process.env.RELEASE_TAG,
    commit: process.env.RELEASE_COMMIT, platform: process.env.TARGET_PLATFORM, arch: process.env.TARGET_ARCH, mode: process.env.TARGET_MODE });
  if (process.env.RELEASE_SMOKE_REPORT) fs.writeFileSync(process.env.RELEASE_SMOKE_REPORT, JSON.stringify(report, null, 2) + '\n');
  console.log(`PASS encrypted PHP ${RELEASE_PHP} / ${report.platform} ${report.arch} ${report.mode} / ${report.tag}`);
}
