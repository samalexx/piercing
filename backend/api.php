<?php

use Piercing\Framework\Header\Headers;
use Piercing\Framework\Kernel\Kernel;
use Psr\Container\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;

const CONFIG_PATH = __DIR__ . '/src/Api/V1/Config/';

require_once __DIR__ . '/lib/vendor/autoload.php';
require_once __DIR__ . '/inc/php/function.php';

// Загружаем .env если есть
$envFile = __DIR__ . '/../.env';
if (file_exists($envFile)) {
    $lines = file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    foreach ($lines as $line) {
        if (str_starts_with(trim($line), '#')) continue;
        if (str_contains($line, '=')) {
            [$key, $val] = explode('=', $line, 2);
            $key = trim($key);
            $val = trim($val);
            if (!getenv($key)) {
                putenv("{$key}={$val}");
                $_ENV[$key] = $val;
            }
        }
    }
}

ini_set('max_execution_time', 0);
ini_set('error_reporting', E_ALL & ~(E_WARNING | E_NOTICE | E_STRICT));

(new Headers())->setBase();

/** @var ContainerInterface $container */
$container = require(CONFIG_PATH . 'container.php');
$container->get('traits');

$kernel = $container->get(Kernel::class);
$response = $kernel->handle(Request::createFromGlobals());
$response->send();