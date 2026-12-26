<?php

declare(strict_types=1);

namespace Datahihi1\TinyEnv;

use Exception;
use RuntimeException;
use Throwable;

use function array_key_exists;
use function count;
use function func_num_args;
use function in_array;
use function is_array;
use function is_bool;
use function is_file;
use function is_readable;
use function is_scalar;
use function is_string;
use function strlen;

/**
 * TinyEnv is a simple environment variable loader for PHP applications from .env files.
 */
class TinyEnv
{
    /**
     * Loaded flag to check if envs have been loaded.
     *
     * @var bool
     */
    protected bool $loaded = false;

    /**
     * Root directories to search for .env files.
     *
     * @var string[]
     */
    protected array $rootDirs;

    /**
     * Cached env values, namespaced by source file to reduce cross-instance poisoning.
     * Structure: [ filePath => [ key => value, ... ], '__global__' => [ ... ] ]
     * Top-level non-array values come from setCache($key, $value) or env($key, $default).
     *
     * @var array<string, array<string, mixed>|mixed>
     */
    protected static array $cache = [];

    /**
     * Fallback/default values used by env($key, $default).
     * Kept in a dedicated namespace so they never override real env data loaded from files.
     */
    private const DEFAULT_NAMESPACE = '__defaults__';

    /**
     * List of .env files to load, in order of priority. `.env` is always loaded first and cannot be removed.
     *
     * @var string[]
     */
    protected array $envFiles = ['.env'];

    /**
     * Current env file being processed (used to namespace writes to the cache).
     *
     * @var string
     */
    protected string $currentEnvFile = '__global__';

    /**
     * Whether to write parsed env values into PHP superglobals (e.g. $_ENV). Default is false for safety.
     *
     * @var bool
     */
    protected bool $populateSuperglobals = false;

    /**
     * Whether to write parsed env values into $_SERVER superglobal. Default is false for safety.
     * @var bool
     */
    protected bool $populateServerglobals = false;

    /**
     * Whether to expose parsed values through the process environment via putenv()/getenv().
     * Default is false for safety.
     *
     * @var bool
     */
    protected bool $populateProcessEnv = false;

    /**
     * Maximum allowed recursive substitution depth to avoid DoS via long/cyclic chains.
     */
    private const MAX_SUBSTITUTION_DEPTH = 10;
    
    /**
     * Maximum number of lines per file
     */
    private const MAX_LINES = 10000;
    
    /**
     * Maximum line length
     */
    private const MAX_LINE_LENGTH = 8192;

    /**
     * Maximum allowed length for any single resolved env value after interpolation.
     * This prevents substitution chains from expanding into unbounded memory usage.
     */
    private const MAX_ENV_VALUE_LENGTH = 65536;

    /**
     * Constructor to initialize the TinyEnv instance.
     *
     * @param string|string[] $rootDirs The root directory to load files from.
     * @param bool            $fastLoad Whether to load all the environment variables immediately.
     * **Note:** `fastLoad` only loads `.env` data immediately; explicit opt-in is still required for
     * populating `$_ENV`, `$_SERVER`, or the process environment.
     * @throws Exception If the .env file cannot be read.
     */
    public function __construct(array|string $rootDirs, bool $fastLoad = false)
    {
        $this->rootDirs = (array) $rootDirs;
        if ($fastLoad) {
            $this->loadInternal([], true);
        }
    }

    /**
     * Opt-in to populate PHP superglobals (e.g. $_ENV) when env values are parsed.
     * Default is false for safety.
     *
     * @param bool $enable
     * @return $this
     */
    public function populateSuperglobals(bool $enable = true): self
    {
        $this->populateSuperglobals = $enable;
        return $this;
    }

    /**
     * Opt-in to populate PHP superglobals (e.g. $_SERVER) when env values are parsed.
     * Default is false for safety.
     * @param bool $enable
     * @return $this
     */
    public function populateServerglobals(bool $enable = true): self
    {
        $this->populateServerglobals = $enable;
        return $this;
    }

    /**
     * Opt-in to expose parsed values through the process environment via getenv()/putenv().
     * Default is false for safety.
     *
     * @param bool $enable
     * @return $this
     */
    public function populateProcessEnv(bool $enable = true): self
    {
        $this->populateProcessEnv = $enable;
        return $this;
    }

    /**
     * Specify which env files to load (in order of priority, earlier files override later ones).
     *
     * @param  array<int, string> $files List of .env files to load, e.g., ['.env', '.env.production', '.env.local']
     * @param  bool               $prioritizeEnv Whether to prioritize `.env` file by ensuring it's loaded first. Default is not.
     * @return self
     */
    public function envfiles(array $files, bool $prioritizeEnv = false): self
    {
        $files = array_values(array_unique($files));

        if ($prioritizeEnv) {
            if (($i = array_search('.env', $files, true)) !== false) {
                unset($files[$i]);
            }
            array_unshift($files, '.env');
        }

        $this->envFiles = array_values($files);
        return $this;
    }

    /**
     * Load environment variables from .env files in the specified root directories.
     *
     * Usage:
     * - $env->load(); // Load all variables
     * - $env->load(['key1', 'key2']); // Load only specific keys
     * - $env->load([], true); // Force reload all variables
     *
     * @param  array<int, string>|string $specificKeys The key or array of keys to load. If empty, loads all.
     * @param  bool                      $forceReload  Whether to force reload even if already loaded.
     * @throws Exception If the .env file cannot be read.
     */
    public function load(array|string $specificKeys = [], bool $forceReload = false, bool $noFile = false): self
    {
        return $this->loadInternal($specificKeys, $forceReload, $noFile);
    }

    /**
     * Load env variables, with option to force reload.
     *
     * @param  array<int, string>|string $specificKeys
     * @param  bool                      $forceReload
     * @return self
     */
    protected function loadInternal(array|string $specificKeys = [], bool $forceReload = false, bool $noFile = false): self
    {
        if ($this->loaded && !$forceReload) {
            return $this;
        }
        if ($forceReload) {
            self::$cache = [];
        }
        $specificKeys = (array) $specificKeys;
        $filter = !empty($specificKeys) ? $specificKeys : null;
        $found = false;
        foreach ($this->rootDirs as $dir) {
            $realDir = realpath($dir);
            if ($realDir === false) {
                continue;
            }
            foreach (array_reverse($this->envFiles) as $fileName) {
                if (str_contains($fileName, '..') || str_contains($fileName, '/') || str_contains($fileName, '\\')) {
                    continue;
                }
                if (!preg_match('/^\.env(\.\w+)?$/', $fileName)) {
                    continue;
                }
                $file = $realDir . DIRECTORY_SEPARATOR . $fileName;
                $realFile = realpath($file);
                if ($realFile === false) {
                    continue;
                }

                $normRealDir = rtrim(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $realDir), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
                $normRealFile = str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $realFile);

                $startsWith = DIRECTORY_SEPARATOR === '\\'
                    ? str_starts_with(strtolower($normRealFile), strtolower($normRealDir))
                    : str_starts_with($normRealFile, $normRealDir);

                if (!$startsWith) {
                    continue;
                }
                if (is_file($realFile) && is_readable($realFile)) {
                    $this->loadEnvFile($realFile, $filter);
                    $found = true;
                }
            }
        }
        if (!$found && !$noFile) {
            $listDirs = implode(", ", $this->rootDirs);
            $listFiles = implode(", ", $this->envFiles);
            throw new RuntimeException("No .env file found in directories: [$listDirs] with [$listFiles]");
        }
        $this->loaded = true;
        return $this;
    }

    /**
     * Parse a line from .env and set $_ENV/cache if valid.
     *
     * Optionally filter by allowed keys.
     *
     * @param array<int, string>|null    $allowedKeys Optional array of allowed keys to filter.
     * If null, all keys are allowed.
     * @param array<string, string>|null $rawMap      Map of raw key=>value from the .env file.
     * Used for cross-line substitution.
     */
    private function parseAndSetEnvLine(string $line, ?array $allowedKeys = null, ?array $rawMap = null): void
    {
        $line = trim((string) $line);
        if ($line === '' || $line[0] === '#') {
            return;
        }
        $eqPos = strpos($line, '=');
        if ($eqPos === false) {
            throw new Exception('Malformed .env line (missing "=")');
        }

        $key = trim(substr($line, 0, $eqPos));
        $value = ltrim(substr($line, $eqPos + 1));
        $value = self::stripEnvComment($value);

        if ($key === '' || !preg_match('/^[A-Z_][A-Z0-9_]*$/i', $key) || strlen($key) > 255) {
            throw new Exception('Malformed .env line - invalid key');
        }

        $trimmedValueForCheck = ltrim(substr($line, $eqPos + 1));
        if ($trimmedValueForCheck !== '' && $trimmedValueForCheck[0] === '=') {
            if (
                !isset($trimmedValueForCheck[1])
                || ($trimmedValueForCheck[1] !== '"' && $trimmedValueForCheck[1] !== "'")
            ) {
                throw new Exception('Malformed .env line - invalid value');
            }
        }

        if ($allowedKeys !== null && !in_array($key, $allowedKeys, true)) {
            return;
        }

        $quoted = false;
        if (strlen($value) >= 2) {
            $first = $value[0];
            $last = $value[strlen($value) - 1];
            if (($first === '"' && $last === '"') || ($first === "'" && $last === "'")) {
                $value = substr($value, 1, -1);
                $quoted = true;
            }
        }

        $value = trim($value, " \t\n\r\0\x0B");

        $visited = [$key];
        $allowedOps = ['', ':-', '-', '?', ':?'];

        $replacer = function (array $m) use (&$visited, $allowedOps, $rawMap, &$replacer): string {
            $var = is_string($m[1] ?? null) ? $m[1] : '';
            $op  = is_string($m[2] ?? null) ? $m[2] : '';
            $arg = is_string($m[3] ?? null) ? $m[3] : '';

            if ($arg !== '' && !preg_match('/^[A-Z0-9_\s-]*$/i', $arg)) {
                throw new Exception("TinyEnv detected invalid characters in substitution argument");
            }

            if (!in_array($op, $allowedOps, true)) {
                throw new Exception("TinyEnv detected invalid substitution operator");
            }

            if (in_array($var, $visited, true)) {
                throw new Exception("TinyEnv detected recursive variable substitution for {$var}");
            }

            if (count($visited) >= self::MAX_SUBSTITUTION_DEPTH) {
                throw new Exception('TinyEnv detected substitution depth exceeded');
            }

            $visited[] = $var;

            $env = $this->getCachedValue($var);
            if ($env === null && array_key_exists($var, $_ENV)) {
                $env = self::stringifyValue($_ENV[$var]);
            }
            if ($env === null && is_array($rawMap) && array_key_exists($var, $rawMap)) {
                $rawVal = self::stripEnvComment((string) $rawMap[$var]);
                $rawVal = trim($rawVal, " \t\n\r\0\x0B");
                if (strlen($rawVal) >= 2) {
                    $first = $rawVal[0];
                    $last = $rawVal[strlen($rawVal) - 1];
                    if (($first === '"' && $last === '"') || ($first === "'" && $last === "'")) {
                        $rawVal = substr($rawVal, 1, -1);
                    }
                }
                $env = str_contains((string)$rawVal, '${')
                    ? preg_replace_callback(
                        '/\${?([A-Z0-9_]+)(:?[-?])?([^}]*)}?/i',
                        $replacer,
                        (string)$rawVal
                    )
                    : (string) $rawVal;
            }

            $resolved = match ($op) {
                ':-' => ($env === null || $env === '') ? $arg : $env,
                '-'  => ($env === null) ? $arg : $env,
                '?'  => ($env === null || $env === '')
                    ? throw new Exception("TinyEnv detected missing required variable: {$var}")
                    : $env,
                ':?' => ($env === null)
                    ? throw ($arg !== '' ? new Exception($arg) : new Exception("TinyEnv detected missing required variable: {$var}"))
                    : $env,
                default => ($env !== null) ? $env : '',
            };

            if (strlen($resolved) > self::MAX_ENV_VALUE_LENGTH) {
                throw new Exception('TinyEnv detected oversized environment value');
            }
            array_pop($visited);
            return $resolved;
        };

        $value = preg_replace_callback('/\$\{([A-Z0-9_]+)(:?[-?])?([^}]*)\}/i', $replacer, $value);
        if (!is_string($value)) {
            throw new Exception('TinyEnv failed to resolve variable substitution');
        }
        if (strlen($value) > self::MAX_ENV_VALUE_LENGTH) {
            throw new Exception('TinyEnv detected oversized environment value');
        }

        // Quoted values are always strings; only unquoted ones are type-detected.
        $typed = $quoted ? $value : self::detectType($value);

        $ns = $this->currentEnvFile;
        $existing = self::$cache[$ns] ?? null;
        $nsCache = (is_array($existing)) ? $existing : [];
        $nsCache[$key] = $typed;
        self::$cache[$ns] = $nsCache;
        if ($this->populateSuperglobals) {
            $_ENV[$key] = $typed;
        }
        if ($this->populateServerglobals) {
            $_SERVER[$key] = $typed;
        }
        if ($this->populateProcessEnv) {
            // The process environment can only hold strings.
            putenv($key . '=' . $value);
        }
    }

    /**
     * Detect the type of an unquoted value.
     *
     * - empty                         => null
     * - true / false (any case)       => bool
     * - canonical integer that fits   => int
     * - anything else                 => string (floats, leading zeros, "+4", out-of-range integers, ...)
     *
     * @param string $value
     * @return string|int|bool|null
     */
    private static function detectType(string $value): string|int|bool|null
    {
        if ($value === '') {
            return null;
        }

        $lower = strtolower($value);
        if ($lower === 'true' || $lower === 'false') {
            return $lower === 'true';
        }

        // Only convert when the round trip is lossless; this also rejects integers beyond PHP_INT_MIN/MAX.
        $int = (int) $value;
        return (string) $int === $value ? $int : $value;
    }

    /**
     * Convert a typed value back to its .env text form, for use in interpolation.
     *
     * @param mixed $value
     * @return string
     */
    private static function stringifyValue(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        return is_scalar($value) ? (string) $value : '';
    }

    /**
     * Retrieve a cached value by name, preferring the current file namespace,
     * then the global namespace, then other namespaces.
     *
     * @param string $var
     * @return string|null
     */
    private function getCachedValue(string $var): ?string
    {
        $ns = $this->currentEnvFile;
        $nsEntry = self::$cache[$ns] ?? null;
        if (is_array($nsEntry) && array_key_exists($var, $nsEntry)) {
            return self::stringifyValue($nsEntry[$var]);
        }
        $globalEntry = self::$cache['__global__'] ?? null;
        if (is_array($globalEntry) && array_key_exists($var, $globalEntry)) {
            return self::stringifyValue($globalEntry[$var]);
        }

        foreach (array_reverse(self::$cache, true) as $file => $map) {
            if ($file === $ns || $file === '__global__') {
                continue;
            }
            if (is_array($map) && array_key_exists($var, $map)) {
                return self::stringifyValue($map[$var]);
            }
        }
        return null;
    }

    /**
     * Remove inline comment (not in quotes) from env value.
     *
     * @param  string $value
     * @return string
     */
    private static function stripEnvComment(string $value): string
    {
        $len = strlen($value);
        $inSingle = false;
        $inDouble = false;
        for ($i = 0; $i < $len; $i++) {
            $c = $value[$i];
            if ($c === '\\') {
                $i++;
                continue;
            }

            if ($c === "'" && !$inDouble) {
                $inSingle = !$inSingle;
            } elseif ($c === '"' && !$inSingle) {
                $inDouble = !$inDouble;
            } elseif ($c === '#' && !$inSingle && !$inDouble) {
                $prev = $i > 0 ? $value[$i - 1] : null;
                if ($i === 0 || preg_match('/\s/', (string) $prev) === 1) {
                    return rtrim(substr($value, 0, $i));
                }
            }
        }
        return $value;
    }

    /**
     * Load environment variables from a specific .env file, optionally filtering by keys.
     *
     * @param  string                  $file   The path to the .env file.
     * @param  array<int, string>|null $filter Array of keys to load, or null to load all.
     * @return bool True if the file was loaded successfully.
     * @throws Exception If the file cannot be read or is not readable.
     */
    protected function loadEnvFile(string $file, ?array $filter = null): bool
    {
        $fh = @fopen($file, 'rb');
        if ($fh === false) {
            throw new Exception("Cannot read file");
        }
        if (!flock($fh, LOCK_SH)) {
            fclose($fh);
            throw new Exception("Cannot lock file");
        }
        $stat = @fstat($fh);
        if ($stat === false) {
            flock($fh, LOCK_UN);
            fclose($fh);
            throw new Exception("File changed during read");
        }

        clearstatcache(true, $file);
        $statPath = @stat($file);
        if ($statPath === false) {
            flock($fh, LOCK_UN);
            fclose($fh);
            throw new Exception("File changed during read");
        }

        $same = false;

        $statIno = $stat['ino'];
        $statDev = $stat['dev'];
        $pathIno = $statPath['ino'];
        $pathDev = $statPath['dev'];
        if ($statIno !== 0 && $pathIno !== 0) {
            $same = ($statIno === $pathIno && $statDev === $pathDev);
        }

        if (!$same) {
            $same = ($stat['size'] === $statPath['size'] && $stat['mtime'] === $statPath['mtime']);
        }

        if (!$same) {
            flock($fh, LOCK_UN);
            fclose($fh);
            throw new Exception("File changed during read");
        }
        $this->currentEnvFile = $file;
        $lines = [];
        $lineCount = 0;
        while (($line = fgets($fh, self::MAX_LINE_LENGTH + 2)) !== false) {
            if (strlen($line) > self::MAX_LINE_LENGTH) {
                flock($fh, LOCK_UN);
                fclose($fh);
                throw new Exception("Line too long");
            }
            $line = rtrim($line, "\r\n");
            if (trim($line) === '') {
                continue;
            }
            $lines[] = $line;
            $lineCount++;
            if ($lineCount > self::MAX_LINES) {
                flock($fh, LOCK_UN);
                fclose($fh);
                throw new Exception("Too many lines");
            }
        }
        flock($fh, LOCK_UN);
        fclose($fh);

        if (empty($lines)) {
            return true;
        }

        $rawMap = [];
        foreach ($lines as $line) {
            $ln = rtrim($line, "\r\n");
            if ($ln === '' || preg_match('/^\s*#/', $ln)) {
                continue;
            }
            $stripped = self::stripEnvComment($ln);
            $parts = explode('=', $stripped, 2);
            if (count($parts) < 2) {
                continue;
            }
            $k = trim($parts[0]);
            $v = ltrim($parts[1]);
            $rawMap[$k] = $v;
        }

        $originalCache = self::$cache;
        try {
            foreach ($lines as $line) {
                $this->parseAndSetEnvLine($line, $filter, $rawMap);
            }
        } catch (Throwable $e) {
            self::$cache = $originalCache;
            $this->currentEnvFile = '__global__';
            throw $e;
        }

        $this->currentEnvFile = '__global__';

        return true;
    }

    /**
     * Merge all cache namespaces into one flat key => value map (later namespace overwrites).
     *
     * @return array<mixed>
     */
    private static function flattenCache(): array
    {
        $flat = [];
        foreach (self::$cache as $ns => $entry) {
            if ($ns === self::DEFAULT_NAMESPACE || !is_array($entry)) {
                continue;
            }
            foreach ($entry as $k => $v) {
                $flat[$k] = $v;
            }
        }
        return $flat;
    }

    /**
     * Get an environment variable by key, or all if key is null.
     *
     * Returns $default if not found.
     *
     * @param  string|null $key     The key of the environment variable.
     * @param  mixed       $default The default value if the key does not exist.
     * @return mixed The value of the environment variable or the default value($default).
     */
    public static function env(?string $key = null, mixed $default = null): mixed
    {
        if ($key === null) {
            if (!empty($_ENV)) {
                return $_ENV;
            }
            return self::flattenCache();
        }

        foreach (array_reverse(self::$cache, true) as $ns => $map) {
            if ($ns === self::DEFAULT_NAMESPACE) {
                continue;
            }
            if (is_array($map) && array_key_exists($key, $map)) {
                return $map[$key];
            }
        }

        if (array_key_exists($key, $_ENV)) {
            return $_ENV[$key];
        }

        $defaultMap = self::$cache[self::DEFAULT_NAMESPACE] ?? [];
        if (is_array($defaultMap) && array_key_exists($key, $defaultMap)) {
            return $defaultMap[$key];
        }

        if (array_key_exists($key, self::$cache) && !is_array(self::$cache[$key])) {
            return self::$cache[$key];
        }

        if (func_num_args() > 1) {
            if (!isset(self::$cache[self::DEFAULT_NAMESPACE]) || !is_array(self::$cache[self::DEFAULT_NAMESPACE])) {
                self::$cache[self::DEFAULT_NAMESPACE] = [];
            }
            self::$cache[self::DEFAULT_NAMESPACE][$key] = $default;
            return $default;
        }

        return $default;
    }

    /**
     * Cache a value by key (not limited to env data).
     *
     * @param string $key   The key to set in the cache.
     * @param mixed  $value The value to set in the cache.
     */
    public static function setCache(string $key, mixed $value): void
    {
        self::$cache[$key] = $value;
    }

    /**
     * Clear the internal cache of env values.
     *
     * @param string|null $key Optional key to clear (namespace or key set via setCache/env default).
     */
    public static function clearCache(?string $key = null): void
    {
        if ($key !== null) {
            unset(self::$cache[$key]);
            return;
        }
        self::$cache = [];
    }
}
