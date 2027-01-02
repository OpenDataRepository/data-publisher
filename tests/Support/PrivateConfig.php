<?php

namespace ODR\Tests\Support;

/**
 * Reads ~/.config/odr-tests/odr-tests.ini (or $ODR_TEST_CONFIG).  The file must not be readable by
 * group or others (mode 0600).  Every value can be overridden by ODR_TEST_<SECTION>_<KEY>.
 */
final class PrivateConfig
{
    private static ?array $data = null;

    public static function path(): string
    {
        $env = getenv('ODR_TEST_CONFIG');
        if (is_string($env) && $env !== '')
            return $env;

        $home = getenv('HOME');
        if (!is_string($home) || $home === '') {
            $pw = function_exists('posix_getpwuid') ? posix_getpwuid(posix_geteuid()) : false;
            $home = $pw['dir'] ?? '';
        }
        return rtrim($home, '/').'/.config/odr-tests/odr-tests.ini';
    }

    public static function exists(): bool
    {
        return is_file(self::path());
    }

    /** Throws when the file exists but is too open. */
    public static function checkPermissions(): void
    {
        $path = self::path();
        if (!is_file($path))
            return;
        $perms = fileperms($path) & 0777;
        if (($perms & 0077) !== 0) {
            throw new \RuntimeException(sprintf(
                'The private test config %s has mode %04o; group/others must have no access.  Run: chmod 600 %s',
                $path, $perms, $path
            ));
        }
    }

    private static function load(): array
    {
        if (self::$data !== null)
            return self::$data;

        self::$data = array();
        $path = self::path();
        if (is_file($path)) {
            self::checkPermissions();
            $parsed = parse_ini_file($path, true, INI_SCANNER_RAW);
            if ($parsed === false)
                throw new \RuntimeException('Could not parse the private test config '.$path);
            foreach ($parsed as $section => $values) {
                if (!is_array($values))
                    continue;
                foreach ($values as $k => $v)
                    self::$data[strtolower($section)][strtolower($k)] = trim(trim((string)$v), "\"'");
            }
        }
        return self::$data;
    }

    public static function envName(string $section, string $key): string
    {
        return 'ODR_TEST_'.strtoupper($section).'_'.strtoupper($key);
    }

    public static function get(string $section, string $key, ?string $default = null): ?string
    {
        $env = getenv(self::envName($section, $key));
        if (is_string($env) && $env !== '')
            return $env;

        $v = self::load()[strtolower($section)][strtolower($key)] ?? null;
        return ($v === null || $v === '') ? $default : $v;
    }

    public static function require(string $section, string $key): string
    {
        $v = self::get($section, $key);
        if ($v === null) {
            throw new \RuntimeException(sprintf(
                'Missing test setting [%s] %s.  Set it in %s (template: tests/odr-tests.ini.dist) or in the environment variable %s.',
                $section, $key, self::path(), self::envName($section, $key)
            ));
        }
        return $v;
    }

    public static function secret(string $section, string $key): ?Secret
    {
        $v = self::get($section, $key);
        return $v === null ? null : new Secret($v);
    }

    /** @return string[] */
    public static function list(string $section, string $key): array
    {
        $v = self::get($section, $key, '');
        return array_values(array_filter(array_map('trim', explode(',', $v)), static fn($s) => $s !== ''));
    }

    /** For tests of this class */
    public static function reset(): void
    {
        self::$data = null;
    }
}
