<?php

declare(strict_types=1);

// Front controller: Apache rewrites all requests here (see .htaccess). Also works as
// router script for PHP's built-in server: php -S localhost:8000 public/index.php

require dirname(__DIR__) . '/rssman/bootstrap.php';

use RssMan\App;
use RssMan\Request;
use RssMan\Response;

try {
    App::fromEnvironment()->handle(Request::fromGlobals())->send();
} catch (\Throwable $error) {
    error_log((string) $error);
    Response::json(['detail' => 'Internal Server Error'], 500)->send();
}
