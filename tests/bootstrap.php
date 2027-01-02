<?php

/**
 * PHPUnit bootstrap.
 *
 * Composer's autoloader lives in vendor/, which in a git worktree is a symlink to the main checkout's
 * vendor/.  Composer resolves its "src/" fallback (and the AppKernel classmap entry) relative to where
 * vendor/ really is, so without the re-pointing below a worktree would silently test the main
 * checkout's code.  Everything here points at THIS checkout.
 */

$root = dirname(__DIR__);

if (defined('ODR_APP_DIR') || getenv('ODR_APP_DIR') !== false) {
    fwrite(STDERR, "Refusing to run: ODR_APP_DIR is set, so this would act on a linked live instance.\n");
    exit(2);
}

// generated files stay private to this user
foreach (array($root.'/var/test', $root.'/var/cache/test') as $dir) {
    if (!is_dir($dir))
        mkdir($dir, 0700, true);
    chmod($dir, 0700);
}

/** @var \Composer\Autoload\ClassLoader $loader */
$loader = require $root.'/app/autoload.php';

$loader->addPsr4('ODR\\Tests\\', __DIR__.'/');
// The empty prefix is composer.json's psr-4 "": "src/" (a fallback dir); there is no separate "ODR\\" root
$loader->setPsr4('', array($root.'/src'));

// AppKernel is classmapped to the main checkout: load ours first, so the classmap is never consulted
require_once $root.'/app/AppKernel.php';

return $loader;
