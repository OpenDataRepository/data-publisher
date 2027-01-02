<?php

namespace ODR\Tests\Functional\Smoke;

use ODR\Tests\Support\FakePheanstalk;
use ODR\Tests\Support\FunctionalTestCase;
use ODR\Tests\Support\TestConfig;

/**
 * The test kernel boots from the rendered, committed configuration, and the basic public/protected
 * behaviour is right.  Reads only: nothing is written to the database.
 */
class SmokeTest extends FunctionalTestCase
{
    public function testKernelUsesTestConfiguration(): void
    {
        $kernel = static::bootKernel();
        $c = static::getContainer();
        $root = TestConfig::projectDir();

        $this->assertSame($root, $kernel->getProjectDir());
        $this->assertSame($root.'/var/cache/test', $kernel->getCacheDir());
        $this->assertSame(TestConfig::cachePrefix(), $c->getParameter('memcached_key_prefix'));
        $this->assertStringStartsWith('odrtest_', $c->getParameter('memcached_key_prefix'));
        $this->assertStringStartsWith($root.'/var/test/', $c->getParameter('odr_tmp_directory'));
        $this->assertStringStartsWith($root.'/var/test/', $c->getParameter('odr.crypto.temp_folder'));
        $this->assertSame('null://null', $c->getParameter('mailer_dsn'));
        $this->assertInstanceOf(FakePheanstalk::class, $c->get('pheanstalk'));
    }

    public function testNothingPointsAtLiveFoldersOrServices(): void
    {
        static::bootKernel();
        $c = static::getContainer();
        $root = TestConfig::projectDir();

        $this->assertSame($root.'/var/test/web', $c->getParameter('odr_web_directory'));
        $this->assertStringStartsWith($root.'/var/test/', $c->getParameter('uploaded_files_path'));
        $this->assertStringContainsString('invalid', $c->getParameter('site_baseurl'));

        // the dev site's own cache prefix is kept among the related prefixes, and is not the test prefix
        $related = $c->getParameter('related_memcached_key_prefixes');
        $this->assertNotEmpty(array_filter($related, static fn($r) => !str_starts_with($r, 'odrtest_')));
        $this->assertNotContains(TestConfig::cachePrefix(), $related);

        // StaticRenderService writes through a client that prefixes its keys
        $service = $c->get('odr.static_render_service');
        $prop = (new \ReflectionClass($service))->getProperty('redis');
        $redis = $prop->getValue($service);
        $options = $redis->getOptions();
        $this->assertSame(TestConfig::cachePrefix().'.', (string)$options->prefix->getPrefix());
    }

    public function testControllersAreLoadedFromThisCheckout(): void
    {
        $file = (new \ReflectionClass(\ODR\AdminBundle\Controller\APIController::class))->getFileName();
        $this->assertStringStartsWith(TestConfig::projectDir().'/', $file);
    }

    public function testPublicAiGuideNeedsNoLogin(): void
    {
        $client = static::createOdrClient();
        $client->request('GET', '/api/v5/ai-guide');

        $this->assertSame(200, $client->getResponse()->getStatusCode());
        $this->assertNotSame('', (string)$client->getResponse()->getContent());
    }

    public function testAdminRedirectsToLogin(): void
    {
        $client = static::createOdrClient();
        $client->request('GET', '/admin');

        $response = $client->getResponse();
        $this->assertTrue($response->isRedirection(), 'expected a redirect, got '.$response->getStatusCode());
        $this->assertStringContainsString('login', (string)$response->headers->get('Location'));
    }

    public function testApiWithoutTokenIsRefused(): void
    {
        $client = static::createOdrClient();
        $client->request('GET', '/api/v5/search/databases.json');

        $this->assertContains($client->getResponse()->getStatusCode(), array(401, 403));
    }

    public function testBadLoginIsRefusedWithoutAnAccount(): void
    {
        $client = static::createOdrClient();
        $client->request('POST', '/api/v5/token', array(), array(), array('CONTENT_TYPE' => 'application/json'),
            json_encode(array('username' => 'odrtest-nobody@example.invalid', 'password' => 'not-a-password')));

        $this->assertSame(401, $client->getResponse()->getStatusCode());
    }
}
