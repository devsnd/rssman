<?php

declare(strict_types=1);

require_once __DIR__ . '/http.php';
require_once __DIR__ . '/feed.php';
require_once __DIR__ . '/youtube.php';
require_once __DIR__ . '/channels.php';
require_once __DIR__ . '/filters.php';
require_once __DIR__ . '/app.php';

// Turn warnings and notices into exceptions instead of printing them into responses.
set_error_handler(static function (int $level, string $message, string $file, int $line): bool {
    if (!(error_reporting() & $level)) {
        return false;
    }
    throw new \ErrorException($message, 0, $level, $file, $line);
});
