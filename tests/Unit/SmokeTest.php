<?php

namespace ODR\Tests\Unit;

use ODR\Tests\Support\Guards;
use ODR\Tests\Support\PrivateConfig;
use ODR\Tests\Support\Redactor;
use ODR\Tests\Support\Secret;
use ODR\Tests\Support\TestConfig;
use PHPUnit\Framework\TestCase;

/** Infrastructure checks that need neither the database nor a kernel. */
class SmokeTest extends TestCase
{
    public function testClassesLoadFromThisCheckout(): void
    {
        $root = dirname(__DIR__, 2);
        $this->assertSame($root, TestConfig::projectDir());

        foreach (array(\AppKernel::class, \ODR\OpenRepository\ApiBundle\ODROpenRepositoryApiBundle::class, \ODR\AdminBundle\Controller\APIController::class) as $class) {
            $file = (new \ReflectionClass($class))->getFileName();
            $this->assertStringStartsWith($root.'/', $file, $class.' was loaded from outside this checkout');
        }
    }

    public function testStaticGuardsPass(): void
    {
        Guards::checkStatic();
        $this->addToAssertionCount(1);
    }

    public function testCachePrefixIsTestPrefix(): void
    {
        $this->assertMatchesRegularExpression('/^odrtest_[a-z0-9]+_[0-9a-f]{8}$/', TestConfig::cachePrefix());
    }

    public function testSecretHidesItself(): void
    {
        $s = new Secret('hunter2-hunter2');
        $this->assertSame('hunter2-hunter2', $s->reveal());
        foreach (array((string)$s, json_encode($s), serialize($s), print_r($s, true), var_export($s, true)) as $out)
            $this->assertStringNotContainsString('hunter2', $out);
        ob_start();
        var_dump($s);
        $this->assertStringNotContainsString('hunter2', ob_get_clean());
    }

    public function testRedactorMasksSensitiveValues(): void
    {
        $jwt = 'eyJhbGciOiJSUzI1NiJ9.eyJ1c2VybmFtZSI6InhAeS56In0.c2lnbmF0dXJlc2lnbg';
        $hex = str_repeat('ab12cd34', 16);
        $text = "user real.person@university.edu and odrtest-a-1@example.invalid; $jwt; \"refresh_token\":\"$hex\"; "
            ."{\"device_code\": \"AbCdEf123456\"}; Authorization: Bearer abcdefghijklmnop";
        $out = Redactor::mask($text);

        $this->assertStringNotContainsString('real.person', $out);
        $this->assertStringContainsString('odrtest-a-1@example.invalid', $out);
        $this->assertStringNotContainsString('eyJhbGci', $out);
        $this->assertStringNotContainsString($hex, $out);
        $this->assertStringNotContainsString('AbCdEf123456', $out);
        $this->assertStringNotContainsString('abcdefghijklmnop', $out);
    }

    public function testPrivateConfigRefusesOpenFile(): void
    {
        $dir = sys_get_temp_dir().'/odrtest_pc_'.bin2hex(random_bytes(4));
        mkdir($dir, 0700);
        $file = $dir.'/x.ini';
        file_put_contents($file, "[db]\nparameters = /nonexistent\n");
        $old = getenv('ODR_TEST_CONFIG');
        try {
            putenv('ODR_TEST_CONFIG='.$file);
            PrivateConfig::reset();

            chmod($file, 0644);
            try {
                PrivateConfig::checkPermissions();
                $this->fail('a world-readable private config must be refused');
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('chmod 600', $e->getMessage());
            }

            chmod($file, 0600);
            PrivateConfig::reset();
            $this->assertSame('/nonexistent', PrivateConfig::get('db', 'parameters'));

            putenv('ODR_TEST_DB_PARAMETERS=/from/env');
            $this->assertSame('/from/env', PrivateConfig::get('db', 'parameters'));
        }
        finally {
            putenv('ODR_TEST_DB_PARAMETERS');
            $old === false ? putenv('ODR_TEST_CONFIG') : putenv('ODR_TEST_CONFIG='.$old);
            PrivateConfig::reset();
            unlink($file);
            rmdir($dir);
        }
    }

    public function testParameterGuardsRefuseUnsafeSettings(): void
    {
        $root = TestConfig::projectDir();
        $good = array(
            'database_host' => 'localhost', 'database_name' => 'odrtest_allowed_db',
            'memcached_key_prefix' => TestConfig::cachePrefix(), 'session_memcached_prefix' => TestConfig::cachePrefix(),
            'odr_tmp_directory' => $root.'/var/test/tmp', 'odr_web_directory' => $root.'/var/test/web',
            'uploaded_files_path' => $root.'/var/test/tmp/uploaded', 'odr.crypto.temp_folder' => $root.'/var/test/crypto',
            'mailer_dsn' => 'null://null',
        );
        $conn = array('host' => 'localhost', 'dbname' => 'odrtest_allowed_db');
        $cache = $root.'/var/cache/test';
        $log = $root.'/var/log';

        putenv('ODR_TEST_DB_ALLOWED_DATABASES=odrtest_allowed_db');
        try {
            Guards::checkParameters($good, $cache, $log, $conn);   // passes
            $this->addToAssertionCount(1);

            $cases = array(
                'mail' => array(array('mailer_dsn' => 'smtp://x') + $good, $conn),
                'host' => array(array('database_host' => 'db.example.org') + $good, $conn),
                'db' => array(array('database_name' => 'other') + $good, $conn),
                'connection host' => array($good, array('host' => 'db.example.org', 'dbname' => 'odrtest_allowed_db')),
                'connection db' => array($good, array('host' => 'localhost', 'dbname' => 'other')),
                'prefix' => array(array('memcached_key_prefix' => 'odr_master') + $good, $conn),
                'web dir' => array(array('odr_web_directory' => '/tmp/elsewhere') + $good, $conn),
                'no connection' => array($good, array()),
            );
            foreach ($cases as $name => list($params, $connection)) {
                try {
                    Guards::checkParameters($params, $cache, $log, $connection);
                    $this->fail('guard did not trip: '.$name);
                } catch (\ODR\Tests\Support\GuardViolation) {
                    $this->addToAssertionCount(1);
                }
            }
        }
        finally {
            putenv('ODR_TEST_DB_ALLOWED_DATABASES');
        }
    }
}
