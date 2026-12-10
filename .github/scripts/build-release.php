<?php

declare(strict_types=1);

use RC\Cli\ArtifactRepository;
use RC\Cli\BuildBinary;
use RC\Cli\BuildComponents;
use RC\Cli\DesktopIcon;
use RC\Cli\EncryptionSources;
use RC\Cli\Filesystem;
use RC\Cli\MacAppSigner;
use RC\Cli\MachOCodeSign;
use RC\Cli\MacosDesktopBundle;
use RC\Cli\MacosMicro;
use RC\Cli\ProcessRunner;
use RC\Helper\Validator;
use app\gateway\model\WebTokenizer;

/**
 * Noninteractive release adapter for the framework's native encrypted builder.
 * Run with PHP >=8.5.12 and -d phar.readonly=0 after composer install --no-dev.
 * The default Windows desktop icon requires GD on the build host.
 * Required environment: RELEASE_TAG, RELEASE_COMMIT, TARGET_PLATFORM,
 * TARGET_ARCH, TARGET_MODE, RELEASE_WORK_DIR and RELEASE_OUTPUT_DIR.
 * Load Composer without ROOT_PATH until there is a private source tree.
 */
$releaseProjectRoot = dirname(__DIR__, 2);
require_once $releaseProjectRoot . '/vendor/autoload.php';

final class GatewayReleaseBuilder
{
    private const PRODUCT = 'rcmaker-codex-gateway';
    private const ROOT_RUNTIME_DIRECTORIES = ['apps', 'config', 'public', 'support', 'vendor', 'view'];
    private const ROOT_RUNTIME_FILES = ['index.php', 'LICENSE', 'NOTICE', 'THIRD_PARTY_NOTICES'];
    private const COMPANION_FILES = ['LICENSE', 'NOTICE', 'THIRD_PARTY_NOTICES', '.env.example'];
    private const STUB_START = "#!/usr/bin/env php\n<?php\ndefine('IN_PHAR', true);\n";
    private const PUBLIC_ENGINE = 'vendor/runchance/rcmaker-php/src/ThirdParty/zxf-captcha/src/Captcha.php';

    /**
     * Validate CI input with the framework Validator and release-specific contracts.
     * @param array<string, mixed> $environment Required release environment values.
     * @return array<string, string> Validated exact tag, commit, target and paths.
     * @throws RuntimeException If an input is missing or violates its contract.
     */
    public static function configuration(array $environment): array
    {
        $rules = [];
        foreach (['RELEASE_TAG', 'RELEASE_COMMIT', 'TARGET_PLATFORM', 'TARGET_ARCH', 'TARGET_MODE', 'RELEASE_WORK_DIR', 'RELEASE_OUTPUT_DIR'] as $name) {
            $rules[$name] = ['rule' => 'string', 'len' => [1, 4096], 'name' => $name];
        }
        $values = (new Validator())->input($environment, $rules, static function ($field): never {
            throw new RuntimeException('Missing or invalid release input: ' . $field);
        });
        if (!preg_match('/\Av(?:0|[1-9][0-9]*)\.(?:0|[1-9][0-9]*)\.(?:0|[1-9][0-9]*)(?:-([0-9A-Za-z-]+(?:\.[0-9A-Za-z-]+)*))?(?:\+[0-9A-Za-z-]+(?:\.[0-9A-Za-z-]+)*)?\z/', $values['RELEASE_TAG'], $tagParts)) {
            throw new RuntimeException('RELEASE_TAG must be a v-prefixed SemVer tag.');
        }
        foreach (explode('.', $tagParts[1] ?? '') as $identifier) {
            if (strlen($identifier) > 1 && ctype_digit($identifier) && $identifier[0] === '0') {
                throw new RuntimeException('Numeric SemVer prerelease identifiers cannot have leading zeroes.');
            }
        }
        if (!preg_match('/\A[a-f0-9]{40}\z/', $values['RELEASE_COMMIT'])) {
            throw new RuntimeException('RELEASE_COMMIT must be a full lowercase Git SHA-1.');
        }
        if (!in_array($values['TARGET_PLATFORM'] . '/' . $values['TARGET_ARCH'], [
            'windows/x86_64', 'linux/x86_64', 'linux/aarch64', 'macos/x86_64', 'macos/aarch64',
        ], true)) {
            throw new RuntimeException('Unsupported release platform/architecture.');
        }
        if (!in_array($values['TARGET_MODE'], ['cli', 'desktop'], true)) {
            throw new RuntimeException('TARGET_MODE must be cli or desktop.');
        }
        foreach (['RELEASE_WORK_DIR', 'RELEASE_OUTPUT_DIR'] as $name) {
            if (!Filesystem::isAbsolute($values[$name]) || preg_match('/[\x00-\x1f]/', $values[$name])) {
                throw new RuntimeException($name . ' must be an absolute local directory path.');
            }
        }
        return $values;
    }

    /**
     * Apply the native builder's exact current policy and additional release exclusions.
     * Only the established runtime roots are distributable; arbitrary root helpers are
     * never implicit runtime input. Runtime JSON, YAML, certificates and assets survive.
     * @param string $relativePath Path relative to the application root.
     * @return bool Whether the entry must be omitted from the protected payload.
     * @throws RuntimeException If the installed native exclusion contract changed.
     */
    public static function excluded(string $relativePath): bool
    {
        static $nativePolicy;
        if ($nativePolicy === null) {
            try {
                $nativePolicy = new ReflectionMethod(BuildBinary::class, 'shouldExcludeByDefault');
            } catch (ReflectionException $error) {
                throw new RuntimeException('Installed framework default exclusion policy is unavailable.', 0, $error);
            }
            if (!$nativePolicy->isStatic()) {
                throw new RuntimeException('Installed framework default exclusion policy changed.');
            }
        }
        $path = Filesystem::normalizeRelative($relativePath);
        if ($nativePolicy->invoke(null, $path)) {
            return true;
        }
        $parts = explode('/', ltrim($path, '/'));
        foreach ($parts as $part) {
            $lower = strtolower($part);
            if ($lower === '.env' || str_starts_with($lower, '.env.') || $lower === '.data') {
                return true;
            }
        }
        if (in_array($parts[0], self::ROOT_RUNTIME_DIRECTORIES, true)) {
            return false;
        }
        return count($parts) !== 1 || !in_array($parts[0], self::ROOT_RUNTIME_FILES, true);
    }

    /**
     * Copy an isolated runtime tree without reading excluded directories or symlinks.
     * @param string $source Existing source checkout with installed dependencies.
     * @param string $target New, empty build source directory in a private work area.
     * @return void
     * @throws RuntimeException If an included symlink or unreadable file is encountered.
     */
    public static function stage(string $source, string $target): void
    {
        Filesystem::mkdir($target);
        Filesystem::copyTree($source, $target, static function (string $path, SplFileInfo $entry): bool {
            // These manifests are read before the native builder filters the PHAR.
            $relative = ltrim($path, '/');
            $buildMetadata = $relative === 'composer.json'
                || preg_match('~\Avendor/runchance/rcmaker-php/src/ThirdParty/[^/]+/composer\.json\z~D', $relative);
            if (!$buildMetadata && self::excluded($path)) {
                return true;
            }
            if ($entry->isLink()) {
                throw new RuntimeException('Release runtime input cannot contain symlinks: ' . $path);
            }
            return false;
        });
        foreach (['index.php', 'vendor/autoload.php'] as $required) {
            if (!is_file($target . '/' . $required)) {
                throw new RuntimeException('Release runtime input is missing: ' . $required);
            }
        }
        self::verifyTokenizerVocabulary($target);
    }

    /**
     * Refuse an unusable tokenizer before protecting and publishing the staged runtime.
     * @param string $sourceRoot Isolated runtime tree; this resource belongs inside the PHAR, not external data.
     * @return void The staged bytes must exactly match upstream, independently of checkout settings.
     * @throws RuntimeException If the vocabulary is missing, unreadable or altered (including CRLF conversion).
     */
    private static function verifyTokenizerVocabulary(string $sourceRoot): void
    {
        $relative = 'apps/gateway/resource/o200k_base.tiktoken';
        $path = $sourceRoot . '/' . $relative;
        $hash = is_file($path) && is_readable($path) ? @hash_file('sha256', $path) : false;
        if (!is_string($hash) || !hash_equals(WebTokenizer::VOCABULARY_SHA256, $hash)) {
            throw new RuntimeException('Release tokenizer vocabulary is missing, unreadable or changed: ' . $relative
                . '. Preserve the pinned file bytes; check Git line-ending conversion before rebuilding.');
        }
    }

    /**
     * Check executable format and the actual 64-bit CPU field without executing it.
     * @param string $binary Built binary path.
     * @param string $platform Exact windows, linux or macos target.
     * @param string $arch Exact x86_64 or aarch64 target.
     * @param string $mode Release mode, including the PE GUI subsystem check for desktops.
     * @return string Validated format name (PE, ELF or Mach-O).
     * @throws RuntimeException If magic, architecture, bitness or file type mismatches.
     */
    public static function inspectBinary(string $binary, string $platform, string $arch, string $mode = 'cli'): string
    {
        $stream = fopen($binary, 'rb');
        if ($stream === false) {
            throw new RuntimeException('Cannot read binary: ' . $binary);
        }
        try {
            $header = fread($stream, 64);
            if ($header === false || strlen($header) < 64) {
                throw new RuntimeException('Binary header is truncated.');
            }
            if ($platform === 'windows' && substr($header, 0, 2) === 'MZ') {
                $offset = unpack('V', substr($header, 60, 4))[1];
                $headerBytes = $mode === 'desktop' ? 94 : 26;
                if ($offset < 64 || $offset > filesize($binary) - $headerBytes || fseek($stream, $offset) !== 0) {
                    throw new RuntimeException('Invalid PE header offset.');
                }
                $pe = fread($stream, $headerBytes);
                if ($pe !== false && strlen($pe) === $headerBytes && substr($pe, 0, 4) === "PE\0\0"
                    && unpack('v', substr($pe, 4, 2))[1] === 0x8664
                    && unpack('v', substr($pe, 24, 2))[1] === 0x20b && $arch === 'x86_64'
                    && ($mode === 'cli' || unpack('v', substr($pe, 92, 2))[1] === 2)) {
                    return 'PE';
                }
            }
            if ($platform === 'macos' && substr($header, 0, 4) === "\xca\xfe\xba\xbe") {
                $layout = MachOCodeSign::inspect($binary);
                $cpus = array_column($layout['architectures'], 'cpu');
                sort($cpus);
                if ($cpus === [7, $arch === 'x86_64' ? 0x01000007 : 0x0100000c]) {
                    MachOCodeSign::verify($binary);
                    return 'Mach-O';
                }
            }
            if ($platform === 'linux' && substr($header, 0, 4) === "\x7fELF"
                && ord($header[4]) === 2 && ord($header[5]) === 1) {
                $type = unpack('v', substr($header, 16, 2))[1];
                $machine = unpack('v', substr($header, 18, 2))[1];
                if (in_array($type, [2, 3], true) && $machine === ($arch === 'x86_64' ? 62 : 183)) {
                    return 'ELF';
                }
            }
            if ($platform === 'macos' && substr($header, 0, 4) === "\xcf\xfa\xed\xfe") {
                $cpu = unpack('V', substr($header, 4, 4))[1];
                $type = unpack('V', substr($header, 12, 4))[1];
                if ($type === 2 && $cpu === ($arch === 'x86_64' ? 0x01000007 : 0x0100000c)) {
                    return 'Mach-O';
                }
            }
            throw new RuntimeException('Binary format or CPU does not match ' . $platform . '/' . $arch . '.');
        } finally {
            fclose($stream);
        }
    }

    /**
     * Extract only the appended PHAR for read-only structural and protection checks.
     * No packaged PHP is included or evaluated. The temporary PHAR stays private.
     * @param string $binary Built binary path.
     * @param string $payloadPath New .phar path inside the private work directory.
     * @param string $sourceRoot Filtered pre-encryption source, for exact entry matching.
     * @param array<string, string> $generated Digests of framework-generated desktop resources.
     * @return array{files:int, php_files:int, signature:string} Verified payload facts.
     * @throws RuntimeException If signature, exclusions, contents or encryption fail.
     */
    public static function inspectPayload(string $binary, string $payloadPath, string $sourceRoot, array $generated = []): array
    {
        $input = fopen($binary, 'rb');
        if ($input === false) {
            throw new RuntimeException('Cannot open binary payload.');
        }
        try {
            [$offset, $length] = self::payloadRange($binary, $input);
            if (fseek($input, $offset) !== 0 || fread($input, strlen(self::STUB_START)) !== self::STUB_START
                || fseek($input, $offset) !== 0) {
                throw new RuntimeException('The binary does not contain the framework PHAR stub.');
            }
            $output = fopen($payloadPath, 'xb');
            if ($output === false) {
                throw new RuntimeException('Cannot create private payload inspection file.');
            }
            try {
                if (stream_copy_to_stream($input, $output, $length) !== $length) {
                    throw new RuntimeException('Cannot extract private payload inspection file.');
                }
            } finally {
                fclose($output);
            }
        } finally {
            fclose($input);
        }
        $phar = new Phar($payloadPath);
        $signature = $phar->getSignature();
        if (!is_array($signature) || $signature['hash_type'] !== 'SHA-256') {
            throw new RuntimeException('Release PHAR must have a verified SHA-256 signature.');
        }
        $expected = self::sourceFiles($sourceRoot) + $generated;
        $publicEngine = isset($expected[self::PUBLIC_ENGINE]) && EncryptionSources::capture($sourceRoot . '/' . self::PUBLIC_ENGINE) !== [];
        $actual = [];
        $phpFiles = 0;
        foreach (new RecursiveIteratorIterator($phar) as $entry) {
            if (!$entry->isFile()) {
                continue;
            }
            $name = substr(str_replace('\\', '/', $entry->getPathname()), strlen('phar://' . str_replace('\\', '/', $payloadPath) . '/'));
            if (!isset($expected[$name])) {
                throw new RuntimeException('Forbidden or unexpected release payload entry: ' . $name);
            }
            $contents = $entry->getContent();
            $unchanged = hash_equals($expected[$name], hash('sha256', $contents));
            if (strtolower(pathinfo($name, PATHINFO_EXTENSION)) === 'php' && !($publicEngine && $name === self::PUBLIC_ENGINE)) {
                ++$phpFiles;
                if (!str_starts_with($contents, "RCMB1\0\0\0") || $unchanged) {
                    throw new RuntimeException('PHP entry was not protected: ' . $name);
                }
            } elseif (!$unchanged) {
                throw new RuntimeException('Runtime resource changed during protection: ' . $name);
            }
            $actual[$name] = true;
        }
        if ($phpFiles === 0 || array_diff_key($expected, $actual) !== [] || !isset($actual['index.php'], $actual['config/release.php'])) {
            throw new RuntimeException('Release PHAR entry inventory is incomplete.');
        }
        return ['files' => count($actual), 'php_files' => $phpFiles, 'signature' => $signature['hash_type']];
    }

    /**
     * Locate the PHAR in either an appended SFX or a signed macOS Micro container.
     * @param string $binary Native executable path.
     * @param resource $input Open binary stream positioned at the beginning.
     * @return array{int, int} Offset and exact PHAR length.
     * @throws RuntimeException If framing or bounds are invalid.
     */
    private static function payloadRange(string $binary, $input): array
    {
        $bytes = filesize($binary);
        if (fread($input, 4) === "\xca\xfe\xba\xbe") {
            // The native Micro appends its Mach-O signature after the PHAR.
            $readMetadata = new ReflectionMethod(MacosMicro::class, 'readMetadata');
            $bounds = $readMetadata->invoke(null, $binary, MachOCodeSign::inspect($binary));
            if ($bounds === null || $bounds['start'] < 0 || $bounds['limit'] <= $bounds['start'] || $bounds['limit'] > $bytes) {
                throw new RuntimeException('Invalid signed macOS Micro payload range.');
            }
            return [$bounds['start'], $bounds['limit'] - $bounds['start']];
        }
        rewind($input);
        $offsets = [];
        $carry = '';
        $position = 0;
        while (!feof($input)) {
            $chunk = fread($input, 1048576);
            if ($chunk === false) {
                throw new RuntimeException('Cannot scan binary payload.');
            }
            $buffer = $carry . $chunk;
            $search = 0;
            while (($found = strpos($buffer, self::STUB_START, $search)) !== false) {
                $offsets[] = $position - strlen($carry) + $found;
                $search = $found + strlen(self::STUB_START);
            }
            $position += strlen($chunk);
            $carry = substr($buffer, -(strlen(self::STUB_START) - 1));
        }
        if (count($offsets) !== 1) {
            throw new RuntimeException('Expected exactly one framework PHAR stub.');
        }
        return [$offsets[0], $bytes - $offsets[0]];
    }

    /**
     * Archive a binary under the stable product entry plus present legal/example files.
     * @param string $binary Validated encrypted binary to archive.
     * @param string $sourceRoot Original checkout supplying public companion files.
     * @param string $archive New .zip (Windows) or .tar.gz (Unix) file path.
     * @param string $platform Exact target platform.
     * @param string $mode CLI or desktop.
     * @param ?string $bundle Signed application bundle for macOS desktop builds.
     * @return array<string> Exact archive entry names.
     * @throws RuntimeException If archive creation or companion copying fails.
     */
    public static function archive(string $binary, string $sourceRoot, string $archive, string $platform, string $mode = 'cli', ?string $bundle = null): array
    {
        $product = self::PRODUCT . ($mode === 'desktop' ? '-desktop' : '');
        $files = [$product . ($platform === 'windows' ? '.exe' : '') => $binary];
        $executable = array_key_first($files);
        if ($mode === 'desktop' && $platform === 'macos') {
            if ($bundle === null || !is_dir($bundle)) {
                throw new RuntimeException('The macOS desktop build did not produce an application bundle.');
            }
            $files = [];
            $executable = MacosDesktopBundle::NAME . '/Contents/MacOS/rcmaker-desktop';
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($bundle, FilesystemIterator::SKIP_DOTS)) as $entry) {
                if ($entry->isLink() || !$entry->isFile()) {
                    throw new RuntimeException('Unexpected macOS app bundle entry: ' . $entry->getFilename());
                }
                $relative = str_replace('\\', '/', substr($entry->getPathname(), strlen($bundle) + 1));
                $files[MacosDesktopBundle::NAME . '/' . $relative] = $entry->getPathname();
            }
            ksort($files);
            if (!isset($files[$executable]) || realpath($files[$executable]) !== realpath($binary)) {
                throw new RuntimeException('The macOS archive must contain the verified bundle executable.');
            }
        }
        foreach (self::COMPANION_FILES as $name) {
            if (is_file($sourceRoot . '/' . $name) && !is_link($sourceRoot . '/' . $name)) {
                $files[$name] = $sourceRoot . '/' . $name;
            }
        }
        if (file_exists($archive)) {
            throw new RuntimeException('Archive already exists: ' . $archive);
        }
        if ($platform === 'windows') {
            $zip = new ZipArchive();
            if ($zip->open($archive, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
                throw new RuntimeException('Cannot create release ZIP.');
            }
            try {
                foreach ($files as $name => $path) {
                    if (!$zip->addFile($path, $name)) {
                        throw new RuntimeException('Cannot add ZIP entry: ' . $name);
                    }
                }
            } finally {
                if (!$zip->close()) {
                    throw new RuntimeException('Cannot finalize release ZIP.');
                }
            }
        } else {
            $tarPath = substr($archive, 0, -3);
            $tar = new PharData($tarPath);
            foreach ($files as $name => $path) {
                $tar->addFile($path, $name);
                $tar[$name]->chmod($name === $executable ? 0755 : 0644);
            }
            $tar->compress(Phar::GZ);
            unset($tar);
            Phar::unlinkArchive($tarPath);
        }
        return array_keys($files);
    }

    /**
     * Build, validate and publish one immutable target without touching live build/.
     * @param string $root Existing Git checkout root with Composer dependencies.
     * @param array<string, mixed> $environment CI release environment.
     * @return array<string, mixed> Published manifest, including artifact checksums.
     * @throws RuntimeException On any failed validation, build or artifact write.
     */
    public static function run(string $root, array $environment): array
    {
        if (PHP_VERSION_ID < 80512 || filter_var(ini_get('phar.readonly'), FILTER_VALIDATE_BOOL)) {
            throw new RuntimeException('Use PHP 8.5.12 or later with -d phar.readonly=0 for release builds.');
        }
        $config = self::configuration($environment);
        $root = realpath($root) ?: throw new RuntimeException('Checkout root does not exist.');
        ProcessRunner::run(['git', 'diff', '--quiet', 'HEAD', '--'], $root);
        ProcessRunner::run(['git', 'diff', '--cached', '--quiet', 'HEAD', '--'], $root);
        // Git's argument-array invocation prevents tag/SHA values becoming shell code.
        $head = trim(self::gitOutput($root, ['rev-parse', '--verify', 'HEAD']));
        if (!hash_equals($config['RELEASE_COMMIT'], $head)) {
            throw new RuntimeException('RELEASE_COMMIT does not match the checked-out HEAD.');
        }
        $tagCommit = trim(self::gitOutput($root, ['rev-parse', '--verify', 'refs/tags/' . $config['RELEASE_TAG'] . '^{commit}']));
        if (!hash_equals($head, $tagCommit)) {
            throw new RuntimeException('RELEASE_TAG does not point to the checked-out commit.');
        }
        $untracked = self::gitOutput($root, ['ls-files', '--others', '-z', '--',
            'apps', 'config', 'public', 'support', 'view', 'index.php', 'LICENSE', 'NOTICE', 'THIRD_PARTY_NOTICES']);
        foreach (array_filter(explode("\0", $untracked)) as $path) {
            if (!self::excluded($path)) {
                throw new RuntimeException('Untracked runtime input cannot be attributed to RELEASE_COMMIT: ' . $path);
            }
        }
        $work = self::privateDirectory($config['RELEASE_WORK_DIR'], $root);
        $output = self::privateDirectory($config['RELEASE_OUTPUT_DIR'], $root);
        if (self::within($work, $output) || self::within($output, $work)) {
            throw new RuntimeException('Release work and output directories must be separate.');
        }
        $sandbox = $work . '/release-' . bin2hex(random_bytes(12));
        if (!mkdir($sandbox, 0700)) {
            throw new RuntimeException('Cannot create an exclusive release work directory.');
        }
        $sandbox = realpath($sandbox) ?: throw new RuntimeException('Cannot resolve release work directory.');
        $published = [];
        try {
            $staged = $sandbox . '/source';
            self::stage($root, $staged);
            $mode = $config['TARGET_MODE'];
            $platform = $config['TARGET_PLATFORM'];
            $arch = $config['TARGET_ARCH'];
            $version = ArtifactRepository::DEFAULT_PHP_VERSION;
            $metadata = [
                'tag' => $config['RELEASE_TAG'], 'commit' => $config['RELEASE_COMMIT'], 'php' => $version,
                'encrypted' => true, 'platform' => $platform, 'arch' => $arch, 'mode' => $mode,
            ];
            self::write($staged . '/config/release.php', "<?php\n\ndeclare(strict_types=1);\n\n// Immutable metadata injected only into the isolated release source.\nreturn " . var_export($metadata, true) . ";\n");
            define('IS_SCRIPT', true);
            define('ROOT_PATH', $staged);
            require_once \Composer\InstalledVersions::getInstallPath('runchance/rcmaker-php') . '/src/Runtime.php';
            $options = [
                'with-php' => $version, 'platform' => $platform, 'arch' => $arch, 'mode' => $mode,
                'encrypt' => true, 'exclude-files' => '.env,.data,data,ssl',
            ];
            if ($mode === 'desktop') {
                $options['desktop-app'] = 'console';
            }
            $built = BuildBinary::execute($staged, $options, static fn(string $line) => print($line . PHP_EOL));
            foreach (['php', 'encrypted', 'platform', 'arch', 'mode'] as $key) {
                if (($built[$key] ?? null) !== $metadata[$key]) {
                    throw new RuntimeException('Native builder returned inconsistent release metadata: ' . $key);
                }
            }
            if ($mode === 'desktop' && ($built['desktop_app'] ?? null) !== 'console') {
                throw new RuntimeException('Native builder returned inconsistent release metadata.');
            }
            $binary = $built['path'];
            $bundle = $built['macos_app_path'] ?? null;
            if ($mode === 'desktop' && $platform === 'macos') {
                if ($bundle === null || ($built['macos_ad_hoc_signed'] ?? false) !== true) {
                    throw new RuntimeException('Native builder did not return a signed macOS application.');
                }
                MacAppSigner::verify($bundle);
                $binary = $bundle . '/Contents/MacOS/rcmaker-desktop';
            }
            $format = self::inspectBinary($binary, $platform, $arch, $mode);
            $generated = [];
            if ($mode === 'desktop') {
                $generated['config/desktop_build.php'] = '';
                $configuredIcon = \RC\Config::get('desktop', 'icon') ?? '';
                if ($platform !== 'windows') {
                    $icon = DesktopIcon::resolve($configuredIcon, $staged);
                    $name = $platform === 'macos' ? 'config/desktop_icon.icns' : 'config/desktop_icon.png';
                    $generated[$name] = hash('sha256', $platform === 'macos' ? DesktopIcon::toIcns($icon) : DesktopIcon::toPng($icon));
                } elseif ($configuredIcon === '' && method_exists(DesktopIcon::class, 'toIco')) {
                    $icon = DesktopIcon::resolve(null, $staged);
                    $generated['config/desktop_icon.ico'] = hash('sha256', DesktopIcon::toIco($icon));
                }
            }
            // Use the native component preparation rules for the expected runtime inventory.
            BuildComponents::prepare($staged, BuildComponents::plan($staged));
            $payload = self::inspectPayload($binary, $sandbox . '/inspection.phar', $staged, $generated);
            $stem = self::PRODUCT . '-' . $config['RELEASE_TAG'] . '-' . $platform
                . ($mode === 'desktop' ? '-desktop' : '') . '-' . $arch;
            $binaryName = $stem . ($platform === 'windows' ? '.exe' : '');
            $archiveName = $stem . ($platform === 'windows' ? '.zip' : '.tar.gz');
            $archivePath = $sandbox . '/' . $archiveName;
            $entries = self::archive($binary, $root, $archivePath, $platform, $mode, $bundle);
            $manifest = $metadata + [
                'host_php' => PHP_VERSION, 'format' => $format, 'payload' => $payload, 'archive_entries' => $entries,
                'binary' => ['name' => $binaryName, 'sha256' => hash_file('sha256', $binary), 'bytes' => filesize($binary)],
                'archive' => ['name' => $archiveName, 'sha256' => hash_file('sha256', $archivePath), 'bytes' => filesize($archivePath)],
            ];
            $manifestName = $stem . '.manifest.json';
            $manifestPath = $sandbox . '/' . $manifestName;
            self::write($manifestPath, json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
            foreach ([$binaryName => $binary, $archiveName => $archivePath, $manifestName => $manifestPath] as $name => $path) {
                $destination = $output . '/' . $name;
                self::publishFile($path, $destination);
                $published[] = $destination;
            }
            if ($platform !== 'windows') {
                chmod($output . '/' . $binaryName, 0755);
            }
            return $manifest;
        } catch (Throwable $error) {
            foreach ($published as $path) {
                Filesystem::removeFile($path);
            }
            throw $error;
        } finally {
            // Only this freshly created random child is ever recursively removed.
            if (!self::within($sandbox, $work) || !preg_match('/\Arelease-[a-f0-9]{24}\z/', basename($sandbox))) {
                throw new RuntimeException('Refusing cleanup outside this release work directory.');
            }
            Filesystem::removePath($sandbox);
        }
    }

    /** Collect distributable source-file digests for exact PHAR inventory checks. */
    private static function sourceFiles(string $root): array
    {
        $plan = BuildComponents::plan($root);
        $files = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $entry) {
            if (!$entry->isFile()) {
                continue;
            }
            $name = str_replace('\\', '/', substr($entry->getPathname(), strlen($root) + 1));
            if (!self::excluded($name) && !BuildComponents::excludes($plan, $name)) {
                $files[$name] = hash_file('sha256', $entry->getPathname());
            }
        }
        return $files;
    }

    /** Resolve and restrict work/output roots before creating any build files. */
    private static function privateDirectory(string $path, string $root): string
    {
        $path = Filesystem::normalizedAbsolute($path);
        $existing = $path;
        $suffix = [];
        while (!file_exists($existing)) {
            array_unshift($suffix, basename($existing));
            $parent = dirname($existing);
            if ($parent === $existing) {
                throw new RuntimeException('Release directory has no existing ancestor.');
            }
            $existing = $parent;
        }
        $existing = realpath($existing) ?: throw new RuntimeException('Cannot resolve release directory ancestor.');
        $path = $existing . ($suffix === [] ? '' : '/' . implode('/', $suffix));
        $generated = $root . '/data/generated';
        if (self::within($root, $path) || (self::within($path, $root) && !self::within($path, $generated))
            || self::samePath($path, $generated)) {
            throw new RuntimeException('Release directories must be outside the checkout or below data/generated.');
        }
        Filesystem::mkdir($path);
        return realpath($path) ?: throw new RuntimeException('Cannot resolve private release directory.');
    }

    /** Compare canonical path boundaries without Windows case or separator ambiguity. */
    private static function within(string $path, string $parent): bool
    {
        $path = str_replace('\\', '/', rtrim($path, '/\\'));
        $parent = str_replace('\\', '/', rtrim($parent, '/\\'));
        if (PHP_OS_FAMILY === 'Windows') {
            $path = strtolower($path);
            $parent = strtolower($parent);
        }
        return $path === $parent || str_starts_with($path, $parent . '/');
    }

    /** Test exact canonical path equality using the same platform-aware comparison. */
    private static function samePath(string $left, string $right): bool
    {
        return self::within($left, $right) && self::within($right, $left);
    }

    /** Capture read-only Git inspection output with shell-free argument arrays. */
    private static function gitOutput(string $root, array $arguments): string
    {
        $process = proc_open(['git', ...$arguments], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root);
        if (!is_resource($process)) {
            throw new RuntimeException('Cannot inspect release Git checkout.');
        }
        fclose($pipes[0]);
        $head = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        if (proc_close($process) !== 0 || $head === false) {
            throw new RuntimeException('Cannot resolve release Git checkout provenance.');
        }
        return $head;
    }

    /** Write an owned private file and fail if the complete content was not stored. */
    private static function write(string $path, string $contents): void
    {
        if (file_put_contents($path, $contents, LOCK_EX) !== strlen($contents)) {
            throw new RuntimeException('Cannot write release file: ' . $path);
        }
    }

    /** Publish one new file exclusively; an existing artifact is never overwritten. */
    private static function publishFile(string $source, string $destination): void
    {
        $stream = @fopen($destination, 'xb');
        if ($stream === false) {
            throw new RuntimeException('Release artifact exists or cannot be created: ' . $destination);
        }
        try {
            Filesystem::copyFileToStream($source, $stream);
        } catch (Throwable $error) {
            fclose($stream);
            Filesystem::removeFile($destination);
            throw $error;
        }
        fclose($stream);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    try {
        $releaseManifest = GatewayReleaseBuilder::run($releaseProjectRoot, getenv());
        echo json_encode($releaseManifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), PHP_EOL;
    } catch (Throwable $releaseError) {
        fwrite(STDERR, 'Release build failed: ' . $releaseError->getMessage() . PHP_EOL);
        exit(1);
    }
}
