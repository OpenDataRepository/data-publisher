<?php

namespace ODR\Tests\Support;

use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Base class for in-process functional tests.
 */
abstract class FunctionalTestCase extends WebTestCase
{
    private $odr_exception_handler;
    private $odr_error_handler;

    protected function setUp(): void
    {
        parent::setUp();
        $this->odr_exception_handler = self::currentExceptionHandler();
        $this->odr_error_handler = self::currentErrorHandler();
    }

    /**
     * Booting the kernel in debug mode registers Symfony's error and exception handlers; put back
     * the ones PHPUnit had, so the test isn't reported as risky.
     */
    protected function tearDown(): void
    {
        parent::tearDown();
        for ($i = 0; $i < 20 && self::currentExceptionHandler() !== $this->odr_exception_handler; $i++)
            restore_exception_handler();
        for ($i = 0; $i < 20 && self::currentErrorHandler() !== $this->odr_error_handler; $i++)
            restore_error_handler();
    }

    private static function currentExceptionHandler()
    {
        $h = set_exception_handler(static fn() => null);
        restore_exception_handler();
        return $h;
    }

    private static function currentErrorHandler()
    {
        $h = set_error_handler(static fn() => false);
        restore_error_handler();
        return $h;
    }

    protected static function createOdrClient(array $server = array()): OdrKernelBrowser
    {
        static::ensureKernelShutdown();
        $kernel = static::bootKernel();

        $client = new OdrKernelBrowser($kernel, array_merge(array('HTTP_HOST' => 'localhost'), $server));
        // so assertResponse*() / assertBrowser*() from WebTestCase work on it
        self::getClient($client);
        return $client;
    }
}
