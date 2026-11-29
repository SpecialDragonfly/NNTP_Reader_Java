<?php

declare(strict_types=1);

// Article numbers are 64-bit; refuse to run on a 32-bit PHP build.
if (PHP_INT_SIZE !== 8) {
    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    echo "This application requires 64-bit PHP (PHP_INT_SIZE is " . PHP_INT_SIZE . ").\n";
    exit;
}

require __DIR__ . '/../vendor/autoload.php';

use GuzzleHttp\Client;
use Reader\App;
use Reader\Db;
use Reader\StatusChecker;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

$twig = new Environment(new FilesystemLoader(__DIR__ . '/../templates'), [
    'autoescape' => 'html',
    'strict_variables' => true,
]);
$status = new StatusChecker(
    new Client(),
    getenv('BACKEND_URL') ?: 'http://backend:8080',
    static fn (): PDO => Db::connect(Db::envFromProcess()),
);

[$code, $html] = (new App($twig, $status))->handle($_SERVER['REQUEST_METHOD'] ?? 'GET', $_SERVER['REQUEST_URI'] ?? '/');
http_response_code($code);
header('Content-Type: text/html; charset=utf-8');
echo $html;
