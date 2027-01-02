<?php

namespace ODR\Tests\Unit\Config;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * On sites that run ODR inside WordPress the web pages are also served under /odr/..., so every web
 * access_control rule must be written '^/(odr/)?x', never plain '^/x' (which would leave /odr/x
 * unprotected, or lock /odr/login out).  setup_api_refresh_tokens.sh rewrites old files with the
 * same list.
 */
class SecurityRulesTest extends TestCase
{
    private const WEB = array(
        'admin', 'edit', 'design', 'login', 'register', 'resetting', 'save_fragment', 'search', 'view',
        'session', 'beanstalk', 'csvexport', 'csvimport', 'jobs', 'redirect', 'profile_edit', 'profile_save',
    );

    /** @return string[] */
    private function paths(): array
    {
        $file = dirname(__DIR__, 3).'/app/config/security.yml.dist';
        $yaml = Yaml::parseFile($file);
        $rules = $yaml['security']['access_control'] ?? null;
        $this->assertIsArray($rules, 'security.yml.dist has no access_control list');
        return array_map(static fn($r) => (string)$r['path'], $rules);
    }

    public function testNoWebRuleIsWrittenWithoutTheOdrPrefix(): void
    {
        $bad = array();
        foreach ($this->paths() as $path) {
            if (!str_starts_with($path, '^/') || str_starts_with($path, '^/(odr/)?'))
                continue;
            if (preg_match('#^\^/('.implode('|', self::WEB).')(?![a-z_])#', $path))
                $bad[] = $path;
        }
        $this->assertSame(array(), $bad, "These web rules must be written '^/(odr/)?x':\n".implode("\n", $bad));
    }

    public function testPrefixedRulesMatchBothMounts(): void
    {
        $seen = 0;
        foreach ($this->paths() as $path) {
            if (!str_starts_with($path, '^/(odr/)?'))
                continue;
            $seen++;
            $rest = substr($path, strlen('^/(odr/)?'));
            // only rules that are a plain word (optionally with a trailing $) can be turned into URLs here
            if (!preg_match('#^[a-z_/]+\$?$#', $rest))
                continue;
            $url = '/'.rtrim($rest, '$');
            $this->assertMatchesRegularExpression('#'.$path.'#', $url, $path);
            $this->assertMatchesRegularExpression('#'.$path.'#', '/odr'.$url, $path);
        }
        $this->assertGreaterThan(20, $seen, 'expected many prefixed web rules');
    }

    public function testEveryWebAreaHasAPrefixedRule(): void
    {
        $paths = $this->paths();
        foreach (self::WEB as $word) {
            $found = false;
            foreach ($paths as $p) {
                if (str_starts_with($p, '^/(odr/)?'.$word))
                    $found = true;
            }
            $this->assertTrue($found, 'no "^/(odr/)?'.$word.'" rule in security.yml.dist');
        }
    }
}
