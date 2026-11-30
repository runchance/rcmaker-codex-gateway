<?php
declare(strict_types=1);
namespace app\gateway_entry\http;

use Workerman\Connection\TcpConnection;
use Workerman\Timer;
use app\gateway\model\CodexCancellation;

/** Read the Codex tool-launch thread from the process owning this exact loopback socket. */
final class CodexCliPeer
{
    /**
     * Inspect the live caller without blocking the ingress event loop on a Windows process.
     * @param TcpConnection $connection Original client socket, before any internal proxy hop.
     * @param callable(?string):void $complete Receives a launch UUID or null if it was not established.
     */
    public static function inspect(TcpConnection $connection, callable $complete): void
    {
        if ($connection->getLocalIp() !== '127.0.0.1' || $connection->getRemoteIp() !== '127.0.0.1') {
            $complete(null);
            return;
        }
        $local = (int) $connection->getLocalPort();
        $peer = (int) $connection->getRemotePort();
        if (PHP_OS_FAMILY === 'Windows') {
            self::windows($connection, $peer, $local, $complete);
            return;
        }
        $complete(PHP_OS_FAMILY === 'Linux' ? self::linux($peer, $local) : null);
    }

    /** Run the bundled, port-scoped probe, keeping its small output off Windows process pipes. */
    private static function windows(TcpConnection $connection, int $peer, int $local, callable $complete): void
    {
        $powershell = rtrim((string) getenv('SystemRoot'), '/\\') . '/System32/WindowsPowerShell/v1.0/powershell.exe';
        $script = @file_get_contents(__DIR__ . '/codex-peer-windows.ps1');
        $output = is_file($powershell) && is_string($script) ? @tempnam(sys_get_temp_dir(), 'rcm-peer-') : false;
        if ($output === false) {
            $complete(null);
            return;
        }
        $script .= "\n[CodexLoopbackPeer]::LaunchThread($peer, $local)";
        $command = [$powershell, '-NoLogo', '-NoProfile', '-NonInteractive', '-EncodedCommand',
            base64_encode(mb_convert_encoding($script, 'UTF-16LE', 'UTF-8'))];
        $child = @proc_open($command, [0 => ['file', 'NUL', 'r'], 1 => ['file', $output, 'w'], 2 => ['file', 'NUL', 'w']],
            $pipes, null, null, ['bypass_shell' => true, 'create_no_window' => true]);
        if (!is_resource($child)) {
            @unlink($output);
            $complete(null);
            return;
        }
        $deadline = microtime(true) + 8;
        $timer = null;
        $timer = Timer::add(0.04, static function () use ($child, $output, $connection, $complete, $deadline, &$timer): void {
            $running = proc_get_status($child)['running'];
            $connected = $connection->getStatus() === TcpConnection::STATUS_ESTABLISHED;
            if ($running && $connected && microtime(true) < $deadline) return;
            Timer::del($timer);
            if ($running) proc_terminate($child);
            proc_close($child);
            $value = !$running && $connected ? trim((string) @file_get_contents($output, false, null, 0, 80)) : '';
            @unlink($output);
            if ($connected) $complete(CodexCancellation::uuid($value) ? strtolower($value) : null);
        });
    }

    /** Pair the IPv4 client row to a local Codex file descriptor, then read only its launch labels. */
    private static function linux(int $peer, int $local): ?string
    {
        $client = sprintf('0100007F:%04X', $peer);
        $server = sprintf('0100007F:%04X', $local);
        $tcp = @fopen('/proc/self/net/tcp', 'rb');
        if ($tcp === false) return null;
        $inode = null;
        try {
            while (($line = fgets($tcp, 1024)) !== false) {
                $fields = preg_split('/\s+/', trim($line));
                if (($fields[1] ?? '') === $client && ($fields[2] ?? '') === $server && ($fields[3] ?? '') === '01') {
                    $inode = $fields[9] ?? null;
                    break;
                }
            }
        } finally {
            fclose($tcp);
        }
        if ($inode === null || !ctype_digit($inode) || $inode === '0') return null;
        $socket = 'socket:[' . $inode . ']';
        foreach (glob('/proc/[0-9]*', GLOB_NOSORT | GLOB_ONLYDIR) ?: [] as $process) {
            $name = trim((string) @file_get_contents($process . '/comm', false, null, 0, 32));
            if ($name !== 'codex' && !str_starts_with($name, 'codex-')) continue;
            if (function_exists('posix_geteuid') && @fileowner($process) !== posix_geteuid()) continue;
            foreach (glob($process . '/fd/*', GLOB_NOSORT) ?: [] as $fd) {
                if (@readlink($fd) !== $socket) continue;
                $environment = @file_get_contents($process . '/environ', false, null, 0, 131072);
                if ($environment === false || @readlink($fd) !== $socket) return null;
                if (preg_match('/(?:\A|\x00)CODEX_THREAD_ID=([0-9a-f-]{36})\x00/i', $environment, $match) !== 1
                    || preg_match('/(?:\A|\x00)CODEX_TOOL_CALL_ID=[^\x00]+\x00/', $environment) !== 1) return null;
                return CodexCancellation::uuid($match[1]) ? strtolower($match[1]) : null;
            }
        }
        return null;
    }
}
