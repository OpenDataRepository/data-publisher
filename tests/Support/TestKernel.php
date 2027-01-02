<?php

namespace ODR\Tests\Support;

use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

/**
 * The kernel the tests boot: AppKernel with its own cache and log folders, the configuration rendered
 * by TestConfig, and the guards.  It refuses to run as a linked instance (ODR_APP_DIR).
 */
class TestKernel extends \AppKernel
{
    public function __construct(string $environment = 'test', bool $debug = true)
    {
        if (defined('ODR_APP_DIR') || getenv('ODR_APP_DIR') !== false)
            throw new GuardViolation('ODR_APP_DIR is set: the test kernel must never run as a linked live instance.');

        Guards::checkStatic();
        TestConfig::render();

        parent::__construct($environment, $debug);
    }

    public function getProjectDir(): string
    {
        return TestConfig::projectDir();
    }

    public function getCacheDir(): string
    {
        return TestConfig::cacheDir();
    }

    public function getLogDir(): string
    {
        return TestConfig::logDir();
    }

    protected function build(ContainerBuilder $container): void
    {
        parent::build($container);

        // StaticRenderService writes unprefixed Redis keys: give it a client whose keys carry the test
        // prefix (client defined in test_overrides.yml), so RedisCleaner sweeps them.
        $container->addCompilerPass(new class implements \Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface {
            public function process(ContainerBuilder $container): void
            {
                if ($container->hasDefinition('odr.static_render_service'))
                    $container->getDefinition('odr.static_render_service')->setArgument('$redis', new Reference('snc_redis.test_prefixed'));
            }
        });
    }

    public function boot(): void
    {
        if ($this->booted)
            return;

        parent::boot();

        try {
            $container = $this->getContainer();
            $bag = $container->getParameterBag();
            $params = array(
                'database_host' => $bag->get('database_host'),
                'database_name' => $bag->get('database_name'),
                'memcached_key_prefix' => $bag->get('memcached_key_prefix'),
                'session_memcached_prefix' => $bag->get('session_memcached_prefix'),
                'odr_tmp_directory' => $bag->get('odr_tmp_directory'),
                'odr_web_directory' => $bag->get('odr_web_directory'),
                'uploaded_files_path' => $bag->get('uploaded_files_path'),
                'odr.crypto.temp_folder' => $bag->get('odr.crypto.temp_folder'),
                'mailer_dsn' => $bag->get('mailer_dsn'),
            );
            // the connection the app will really use (getParams() does not connect)
            $connection = $container->get('doctrine')->getConnection();
            Guards::checkParameters($params, $this->getCacheDir(), $this->getLogDir(), $connection->getParams());
        } catch (GuardViolation $e) {
            Guards::trip($e);   // stops the whole run
        } catch (\Throwable $e) {
            $this->shutdown();
            throw $e;
        }
    }

    public function registerContainerConfiguration(LoaderInterface $loader): void
    {
        $loader->load(TestConfig::configDir().'/parameters_base.yml');

        // Before the test overrides replace it: remember the site's own cache prefix, and add it to the
        // related prefixes, so the dev site's cache still hears about changes the tests make.
        $loader->load(static function (ContainerBuilder $container) {
            if (!$container->hasParameter('memcached_key_prefix'))
                return;
            $original = $container->getParameter('memcached_key_prefix');
            $related = $container->hasParameter('related_memcached_key_prefixes') ? $container->getParameter('related_memcached_key_prefixes') : array();
            if (!is_array($related))
                $related = array();
            if (is_string($original) && $original !== '' && !str_starts_with($original, TestConfig::REDIS_PREFIX_ROOT) && !in_array($original, $related, true))
                $related[] = $original;
            $container->setParameter('related_memcached_key_prefixes', $related);
        });

        $loader->load(TestConfig::configDir().'/test_overrides.yml');
    }
}
