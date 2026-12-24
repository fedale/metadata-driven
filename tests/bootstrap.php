<?php

use Symfony\Component\Dotenv\Dotenv;

require dirname(__DIR__).'/vendor/autoload.php';

if (method_exists(Dotenv::class, 'bootEnv')) {
    (new Dotenv())->bootEnv(dirname(__DIR__).'/.env');
}

if ($_SERVER['APP_DEBUG']) {
    umask(0000);
}

// Tests running at the same time, each process with a TEST_TOKEN of its own, get a temporary
// directory each, as they get a database: some check that nothing is left behind in it. PHP
// reads TMPDIR once, at the first sys_get_temp_dir(): nothing may call it before.
if (is_string($token = $_SERVER['TEST_TOKEN'] ?? null) && '' !== $token) {
    $directory = (getenv('TMPDIR') ?: '/tmp').'/md-tests'.$token;
    if (!is_dir($directory)) {
        mkdir($directory);
    }
    putenv('TMPDIR='.$directory);
    if (sys_get_temp_dir() !== $directory) {
        throw new RuntimeException('The temporary directory was read before tests/bootstrap.php set it.');
    }
}
