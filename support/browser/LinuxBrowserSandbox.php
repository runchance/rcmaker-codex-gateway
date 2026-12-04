<?php
declare(strict_types=1);
namespace support\browser;

use app\gateway\model\GatewayError;
use app\gateway\model\NetworkTransport;

/** On-demand, system-authorized setup of the sandbox used by the private Linux Chrome. */
final class LinuxBrowserSandbox
{
    public const UNAVAILABLE = 'BROWSER_LINUX_SANDBOX_UNAVAILABLE';
    public const WAIT_SECONDS = 480;
    private const PACKAGE_SIZE = 165252;
    // Debian bookworm-security chromium-sandbox 156.0.8078.114-1~deb12u1 amd64.
    // Verified against Debian's signed repository before pinning these bytes.
    private const PACKAGE_HASH = '95cf0fa4de92426ea4d6aa2b84f84696ef989b853129242c966bab4f3b2264ad';
    private const PACKAGE_URLS = [
        'https://deb.debian.org/debian-security/pool/updates/main/c/chromium/chromium-sandbox_156.0.8078.114-1~deb12u1_amd64.deb',
        'https://snapshot.debian.org/file/5d2ccf0b9aa212652b88def431507c5aadeeee17',
    ];
    private const HELPER = '/opt/rcmaker-codex-gateway/chrome-sandbox';

    /** @return bool Whether this desktop can ask PolicyKit to install the Linux x86_64 helper. */
    public static function canInstall(): bool
    {
        return PHP_OS_FAMILY === 'Linux' && (BrowserPlatform::detect()['cft_platform'] ?? null) === 'linux64'
            && function_exists('proc_open') && function_exists('posix_geteuid') && posix_geteuid() !== 0
            && is_executable('/usr/bin/pkexec') && is_executable('/usr/bin/dpkg-deb') && is_executable('/usr/bin/timeout');
    }

    /** @return string|null An installed root-owned sandbox helper with a trusted path. */
    public static function helper(): ?string
    {
        foreach ([self::HELPER, '/usr/lib/chromium/chrome-sandbox', '/opt/google/chrome/chrome-sandbox'] as $path) {
            if (self::trustedHelper($path)) return $path;
        }
        return null;
    }

    /** Verify ownership, permissions and each parent before passing the helper to Chrome. */
    private static function trustedHelper(string $path): bool
    {
        clearstatcache(true, $path);
        if (realpath($path) !== $path || !is_file($path) || !is_executable($path)) return false;
        $stat = @stat($path);
        if ($stat === false || $stat['uid'] !== 0 || ($stat['mode'] & 04001) !== 04001
            || ($stat['mode'] & 0022) !== 0) return false;
        for ($directory = dirname($path); $directory !== '/'; $directory = dirname($directory)) {
            $stat = @lstat($directory);
            if ($stat === false || $stat['uid'] !== 0 || ($stat['mode'] & 0022) !== 0
                || ($stat['mode'] & 0170000) !== 0040000) return false;
        }
        return true;
    }

    /**
     * Run setup in a child so download and authentication never block the browser worker.
     * @param array $revision Immutable network revision selected in the console.
     * @return int Result code consumed by the owning worker.
     */
    public static function install(#[\SensitiveParameter] array $revision): int
    {
        if (!self::canInstall()) return 12;
        if (self::helper() !== null) return 0;
        $package = tmpfile();
        if ($package === false) return 13;
        $process = null;
        try {
            try {
                if (!self::download($revision, $package)) return 13;
            } catch (\Throwable) {
                return 13;
            }

            // Only the fixed installer runs with authorization. The package is
            // handed to it as an open descriptor, and verified again in root's staging directory.
            $process = @proc_open(['/usr/bin/timeout', '--foreground', '300s', '/usr/bin/pkexec',
                '--disable-internal-agent', '/bin/bash', '-c', self::installerScript(), 'rcmaker-chrome-sandbox'],
                [0 => $package, 1 => ['file', '/dev/null', 'a'], 2 => ['file', '/dev/null', 'a']], $pipes);
            if (!is_resource($process)) return 12;
            if (function_exists('pcntl_signal') && function_exists('pcntl_async_signals')) {
                pcntl_async_signals(true);
                pcntl_signal(SIGTERM, static function () use ($process): void {
                    if (is_resource($process)) proc_terminate($process);
                });
            }
            $exit = proc_close($process);
            $process = null;
            return match ($exit) {
                0 => self::helper() !== null ? 0 : 14,
                126 => 11,
                127 => 12,
                124 => 15,
                default => 14,
            };
        } finally {
            if (is_resource($process)) proc_terminate($process);
            fclose($package);
        }
    }

    /** @param resource $package Local open stream. @return bool Whether it contains the exact pinned package. */
    private static function download(array $revision, $package): bool
    {
        foreach (self::PACKAGE_URLS as $url) {
            rewind($package);
            ftruncate($package, 0);
            $client = curl();
            try {
                NetworkTransport::configure($client, $revision, $url, 75, 15);
                $client->setOpt(CURLOPT_MAXFILESIZE, self::PACKAGE_SIZE);
                $client->setFile($package);
                $client->progress(static fn($handle, $total, $downloaded): int => $downloaded > self::PACKAGE_SIZE ? 1 : 0);
                $client->get($url);
                if ((int) $client->curlErrorCode !== 0 || (int) $client->httpStatusCode !== 200) continue;
                rewind($package);
                $bytes = stream_get_contents($package, self::PACKAGE_SIZE + 1);
                if (is_string($bytes) && strlen($bytes) === self::PACKAGE_SIZE
                    && hash_equals(self::PACKAGE_HASH, hash('sha256', $bytes))) {
                    rewind($package);
                    return true;
                }
            } finally {
                $client->close();
            }
        }
        return false;
    }

    /** @return string Fixed PolicyKit command body. No user-supplied arguments, URLs or paths enter it. */
    private static function installerScript(): string
    {
        $script = <<<'SH'
set -euo pipefail
umask 077
export PATH=/usr/bin:/bin:/usr/sbin:/sbin
[[ "$(id -u)" == 0 ]]

trusted_directory() {
    [[ -d "$1" && ! -L "$1" && "$(stat -c %u -- "$1")" == 0 ]] || return 1
    local mode
    mode="$(stat -c %a -- "$1")"
    (( (8#$mode & 022) == 0 ))
}

trusted_directory /opt
target=/opt/rcmaker-codex-gateway
work="$(mktemp -d /tmp/rcmaker-chrome-sandbox.XXXXXXXX)"
part=''
trap 'if [[ -n "$part" ]]; then rm -f -- "$part"; fi; rm -rf -- "$work"' EXIT
head -c __PACKAGE_LIMIT__ > "$work/component.deb"
printf '%s  %s\n' '__PACKAGE_HASH__' "$work/component.deb" | sha256sum --check --strict --status
dpkg-deb --extract "$work/component.deb" "$work/component"

if [[ ! -e "$target" && ! -L "$target" ]]; then mkdir -m 0755 -- "$target" || [[ -d "$target" ]]; fi
trusted_directory "$target"
install -m 0644 -- "$work/component/usr/share/doc/chromium-sandbox/copyright" "$target/chrome-sandbox.copyright"
part="$(mktemp "$target/.chrome-sandbox.XXXXXXXX")"
install -o root -g root -m 4755 -- "$work/component/usr/lib/chromium/chrome-sandbox" "$part"
mv -fT -- "$part" "$target/chrome-sandbox"
part=''
SH;
        return str_replace(['__PACKAGE_LIMIT__', '__PACKAGE_HASH__'], [(string) (self::PACKAGE_SIZE + 1), self::PACKAGE_HASH], $script);
    }

    /** @return GatewayError Safe command failure, without raw download or desktop authentication output. */
    public static function failure(int $exit): GatewayError
    {
        return match ($exit) {
            11 => new GatewayError('BROWSER_SANDBOX_AUTH_CANCELLED', '已取消 Chrome 沙箱安装授权。', 409),
            12 => new GatewayError('BROWSER_SANDBOX_AUTH_UNAVAILABLE', '无法请求 Chrome 沙箱安装授权。请从普通用户的 Linux 桌面会话重试。', 503),
            13 => new GatewayError('BROWSER_SANDBOX_DOWNLOAD_FAILED', '无法下载或验证 Chrome 沙箱组件，请检查当前网络后重试。', 503),
            15 => new GatewayError('BROWSER_SANDBOX_SETUP_TIMEOUT', '等待 Chrome 沙箱安装超时，请重试。', 503),
            default => new GatewayError('BROWSER_SANDBOX_SETUP_FAILED', '未能安装 Chrome 沙箱组件。', 503),
        };
    }
}
