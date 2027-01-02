<?php

namespace ODR\Tests\Support;

/**
 * Safety checks that must pass before the suite touches anything.  A failing guard stops the run.
 */
final class Guards
{
    /** Checks that need no configuration and no database: run when PHPUnit starts. */
    public static function checkStatic(): void
    {
        if (defined('ODR_APP_DIR') || getenv('ODR_APP_DIR') !== false)
            throw new GuardViolation('ODR_APP_DIR is set: this would act on a linked live instance.');

        PrivateConfig::checkPermissions();

        $project = TestConfig::projectDir();
        foreach (array('cache' => TestConfig::cacheDir(), 'log' => TestConfig::logDir(), 'test data' => TestConfig::testDir(), 'web' => TestConfig::webDir()) as $what => $dir)
            self::checkDir($what, $dir);

        $prefix = TestConfig::cachePrefix();
        if (!str_starts_with($prefix, TestConfig::REDIS_PREFIX_ROOT))
            throw new GuardViolation('The Redis prefix does not start with '.TestConfig::REDIS_PREFIX_ROOT);

        // the autoloader must point at THIS checkout
        foreach (array('AppKernel', 'ODR\\AdminBundle\\ODRAdminBundle') as $class) {
            $file = (new \ReflectionClass($class))->getFileName();
            if (!self::isInside((string)$file, $project))
                throw new GuardViolation($class.' was loaded from outside this checkout; the bootstrap did not re-point the autoloader.');
        }
    }

    private static bool $tripped = false;

    public static function tripped(): bool
    {
        return self::$tripped;
    }

    /**
     * A guard failed: stop the WHOLE run (not just the current test) with exit code 2.
     */
    public static function trip(\Throwable $e): never
    {
        self::$tripped = true;
        fwrite(STDERR, "\nODR test guard failed: ".$e->getMessage()."\nThe run was stopped; nothing further was executed.\n");
        exit(2);
    }

    /**
     * Checks on the compiled parameters of a booted test kernel and on the connection the app will really
     * use (its params, read without connecting).
     *
     * @param array $connection_params Doctrine DBAL connection params (host, dbname, unix_socket, ...)
     */
    public static function checkParameters(array $p, string $cacheDir, string $logDir, array $connection_params = array()): void
    {
        $hosts = array('localhost', '127.0.0.1', '::1');
        $allowed = PrivateConfig::list('db', 'allowed_databases');
        if (empty($allowed))
            throw new GuardViolation('No [db] allowed_databases in the private test config ('.PrivateConfig::path().'); refusing to guess.');

        // the parameters...
        $host = (string)($p['database_host'] ?? '');
        if (!in_array($host, $hosts, true))
            throw new GuardViolation('The database host is not localhost.');
        if (!in_array((string)($p['database_name'] ?? ''), $allowed, true))
            throw new GuardViolation('The configured database is not in [db] allowed_databases.');

        // ...and the connection itself
        if (!empty($connection_params)) {
            $chost = (string)($connection_params['host'] ?? '');
            $socket = (string)($connection_params['unix_socket'] ?? '');
            if ($socket === '' && !in_array($chost, $hosts, true))
                throw new GuardViolation('The database connection does not point at localhost or a local socket.');
            if ($socket === '' && $chost === '')
                throw new GuardViolation('The database connection has no host.');
            if (!in_array((string)($connection_params['dbname'] ?? ''), $allowed, true))
                throw new GuardViolation('The database connection uses a database that is not in [db] allowed_databases.');
        }
        else {
            throw new GuardViolation('The database connection parameters are unavailable to check.');
        }

        foreach (array('memcached_key_prefix', 'session_memcached_prefix') as $k) {
            $v = (string)($p[$k] ?? '');
            if (!str_starts_with($v, TestConfig::REDIS_PREFIX_ROOT))
                throw new GuardViolation($k.' does not start with '.TestConfig::REDIS_PREFIX_ROOT);
        }

        if (($p['mailer_dsn'] ?? null) !== 'null://null')
            throw new GuardViolation('mailer_dsn is not null://null: the tests could send real mail.');

        self::checkDir('kernel cache', $cacheDir);
        self::checkDir('kernel log', $logDir);
        self::checkDir('tmp', (string)($p['odr_tmp_directory'] ?? ''));
        self::checkDir('web', (string)($p['odr_web_directory'] ?? ''));
        self::checkDir('uploaded files', (string)($p['uploaded_files_path'] ?? ''));
        self::checkDir('crypto', (string)($p['odr.crypto.temp_folder'] ?? ''));
    }

    private static function checkDir(string $what, string $dir): void
    {
        if ($dir === '')
            throw new GuardViolation('The '.$what.' directory is not set.');
        if (!self::isInside($dir, TestConfig::projectDir()))
            throw new GuardViolation('The '.$what.' directory is outside this checkout.');
        foreach (self::protectedRoots() as $root) {
            if (self::isInside($dir, $root))
                throw new GuardViolation('The '.$what.' directory is inside a protected live location ('.$root.').');
        }
    }

    /**
     * Everything the live dev sites use: each instance root from instances.list, the web/, var/ and app/
     * those instances resolve to (they may be symlinks into another checkout), and the checkout that
     * vendor/ is linked to (when it is not this one): its web/ is the live web root.
     *
     * @return string[]
     */
    public static function protectedRoots(): array
    {
        $project = self::normalize(TestConfig::projectDir());
        $roots = self::instanceRoots();

        $checkouts = $roots;
        $vendor = realpath(TestConfig::projectDir().'/vendor');
        if ($vendor !== false && self::normalize(dirname($vendor)) !== $project)
            $checkouts[] = self::normalize(dirname($vendor));

        $out = $roots;
        foreach ($checkouts as $c) {
            foreach (array('web', 'var', 'app') as $sub) {
                $real = realpath($c.'/'.$sub);
                if ($real !== false && !self::isInside(TestConfig::projectDir(), $real))
                    $out[] = $real;
            }
        }
        return array_values(array_unique($out));
    }

    /** @return string[] roots listed in instances.list of this checkout and of the checkout vendor/ links to */
    public static function instanceRoots(): array
    {
        $project = TestConfig::projectDir();
        $files = array($project.'/app/config/instances.list');
        $vendor = realpath($project.'/vendor');
        if ($vendor !== false)
            $files[] = dirname($vendor).'/app/config/instances.list';

        $roots = array();
        foreach (array_unique($files) as $f) {
            if (!is_file($f))
                continue;
            foreach (file($f, FILE_IGNORE_NEW_LINES) ?: array() as $line) {
                $line = trim(preg_replace('/#.*/', '', $line));
                if ($line === '')
                    continue;
                $roots[] = self::normalize(preg_split('/\s+/', $line)[0]);
            }
        }
        return array_values(array_unique($roots));
    }

    public static function isInside(string $path, string $root): bool
    {
        $path = self::normalize($path);
        $root = rtrim(self::normalize($root), '/');
        return $path === $root || str_starts_with($path, $root.'/');
    }

    /** realpath for paths that may not exist yet: resolve the nearest existing ancestor */
    public static function normalize(string $path): string
    {
        $path = rtrim($path, '/');
        $tail = array();
        $cur = $path;
        while ($cur !== '' && $cur !== '/' && ($real = realpath($cur)) === false) {
            array_unshift($tail, basename($cur));
            $cur = dirname($cur);
        }
        $base = ($cur === '' || $cur === '/') ? '' : realpath($cur);
        $out = $base.(empty($tail) ? '' : '/'.implode('/', $tail));
        return $out === '' ? '/' : $out;
    }
}
