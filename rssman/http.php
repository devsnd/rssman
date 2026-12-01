<?php

declare(strict_types=1);

namespace RssMan;

/** Error response with a JSON body {"detail": ...}. */
class HttpError extends \Exception
{
    /** @param string|list<array<string, mixed>> $detail */
    public function __construct(public readonly int $status, public readonly string|array $detail)
    {
        parent::__construct(is_string($detail) ? $detail : json_encode($detail, JSON_UNESCAPED_SLASHES));
    }
}

final class Request
{
    public function __construct(
        public readonly string $method,
        /** Path relative to the application root, e.g. "/channel/my-show". */
        public readonly string $path,
        public readonly string $query = '',
        public readonly string $body = '',
        /** Full request URL, used for self links in feeds. */
        public readonly string $url = 'http://localhost/',
    ) {
    }

    public static function fromGlobals(): self
    {
        $uri = $_SERVER['REQUEST_URI'] ?? '/';
        $queryStart = strpos($uri, '?');
        $path = $queryStart === false ? $uri : substr($uri, 0, $queryStart);

        // Strip the directory of the front controller, so the app also works in a subdirectory.
        $script = $_SERVER['SCRIPT_NAME'] ?? '';
        $base = str_ends_with($script, '/index.php') ? substr($script, 0, -strlen('/index.php')) : '';
        if ($base !== '' && str_starts_with($path, $base . '/')) {
            $path = substr($path, strlen($base));
        }
        if ($path === '/index.php' || $path === '') {
            $path = '/';
        }

        $https = strtolower((string) ($_SERVER['HTTPS'] ?? 'off')) !== 'off' && ($_SERVER['HTTPS'] ?? '') !== '';
        $forwardedProto = strtolower(trim(explode(',', (string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''))[0]));
        $scheme = in_array($forwardedProto, ['http', 'https'], true) ? $forwardedProto : ($https ? 'https' : 'http');
        $host = $_SERVER['HTTP_HOST'] ?? $_SERVER['SERVER_NAME'] ?? 'localhost';

        return new self(
            strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')),
            $path,
            (string) ($_SERVER['QUERY_STRING'] ?? ''),
            (string) file_get_contents('php://input'),
            "$scheme://$host$uri",
        );
    }
}

final class Response
{
    /** @param array<string, string> $headers */
    public function __construct(
        public readonly int $status = 200,
        public readonly string $body = '',
        public readonly array $headers = [],
    ) {
    }

    public static function json(mixed $data, int $status = 200): self
    {
        $body = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        return new self($status, $body, ['Content-Type' => 'application/json']);
    }

    public function send(): void
    {
        http_response_code($this->status);
        foreach ($this->headers as $name => $value) {
            header("$name: $value");
        }
        echo $this->body;
    }
}

/**
 * Parse a query string into (key, value) pairs, keeping repeated keys
 * (PHP's parse_str() would only keep the last "fields" value).
 *
 * @return list<array{0: string, 1: string}>
 */
function parseQuery(string $query): array
{
    $pairs = [];
    foreach (explode('&', $query) as $part) {
        if ($part === '') {
            continue;
        }
        [$key, $value] = array_pad(explode('=', $part, 2), 2, '');
        $pairs[] = [scrubUtf8(urldecode($key)), scrubUtf8(urldecode($value))];
    }
    return $pairs;
}

/** Replace invalid UTF-8 sequences with U+FFFD. */
function scrubUtf8(string $value): string
{
    if (preg_match('//u', $value) === 1) {
        return $value;
    }
    return htmlspecialchars_decode(htmlspecialchars($value, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8'), ENT_NOQUOTES);
}

/** Number of characters (code points) of a UTF-8 string. */
function charLength(string $value): int
{
    return (int) preg_match_all('/./su', $value);
}

function isHttpUrl(string $url): bool
{
    $parts = parse_url($url);
    return $parts !== false
        && in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
        && ($parts['host'] ?? '') !== '';
}

/**
 * One entry of a 422 response: {"detail": [{"type", "loc", "msg"}, ...]}.
 *
 * @param list<string|int> $loc
 * @return array{type: string, loc: list<string|int>, msg: string}
 */
function fieldError(string $type, array $loc, string $msg): array
{
    return ['type' => $type, 'loc' => $loc, 'msg' => $msg];
}

/** @param list<array<string, mixed>> $errors */
function validationError(array $errors): HttpError
{
    return new HttpError(422, $errors);
}
