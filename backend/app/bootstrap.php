<?php

declare(strict_types=1);

use App\Config\Env;
use App\Core\ExceptionHandler;

define('BASE_PATH', dirname(__DIR__));

// PSR-4 style autoloader for the App\ namespace (no Composer dependency required).
spl_autoload_register(static function (string $class): void {
    if (!str_starts_with($class, 'App\\')) {
        return;
    }
    $file = BASE_PATH . '/app/' . str_replace('\\', '/', substr($class, 4)) . '.php';
    if (is_file($file)) {
        require $file;
    }
});

Env::load(BASE_PATH . '/.env');
date_default_timezone_set(Env::get('APP_TIMEZONE', 'Asia/Manila'));

ini_set('display_errors', '0');
error_reporting(E_ALL);
ExceptionHandler::register();
