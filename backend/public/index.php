<?php

declare(strict_types=1);

use App\Config\Env;
use App\Core\Request;
use App\Core\Router;

require dirname(__DIR__) . '/app/bootstrap.php';

header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: same-origin');
header('Cache-Control: no-store');

$router = new Router();
require BASE_PATH . '/routes/api.php';

$router->dispatch(Request::fromGlobals(rtrim(Env::get('APP_BASE_PATH', ''), '/')));
