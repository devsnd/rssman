<?php

declare(strict_types=1);

use RssMan\App;
use RssMan\Request;
use RssMan\Response;

const FIXTURES = __DIR__ . '/fixtures';
const INDEX_HTML = __DIR__ . '/../rssman/static/index.html';

final class AssertionFailed extends \Exception
{
}

function assertSame(mixed $expected, mixed $actual, string $message = ''): void
{
    if ($expected !== $actual) {
        throw new AssertionFailed(sprintf(
            "%sexpected %s, got %s",
            $message === '' ? '' : "$message: ",
            var_export($expected, true),
            var_export($actual, true),
        ));
    }
}

function assertTrue(bool $condition, string $message = 'assertion failed'): void
{
    if (!$condition) {
        throw new AssertionFailed($message);
    }
}

function assertContains(string $needle, string $haystack): void
{
    assertTrue(str_contains($haystack, $needle), "'$needle' not found in output");
}

/** @return mixed the exception thrown by $callback, asserting its class */
function assertThrows(string $class, callable $callback): \Throwable
{
    try {
        $callback();
    } catch (\Throwable $error) {
        assertTrue($error instanceof $class, "expected $class, got " . get_class($error) . ': ' . $error->getMessage());
        return $error;
    }
    throw new AssertionFailed("expected $class to be thrown");
}

/** @var list<string> */
$GLOBALS['temporaryDirectories'] = [];

function temporaryDirectory(): string
{
    $directory = sys_get_temp_dir() . '/rssman-test-' . bin2hex(random_bytes(6));
    mkdir($directory);
    $GLOBALS['temporaryDirectories'][] = $directory;
    return $directory;
}

function removeTemporaryDirectories(): void
{
    foreach ($GLOBALS['temporaryDirectories'] as $directory) {
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($directory);
    }
    $GLOBALS['temporaryDirectories'] = [];
}

/** Calls the app in-process; downloads are answered by $download and recorded. */
final class TestClient
{
    /** @var list<string> */
    public array $requested = [];
    public readonly string $channelsDirectory;
    public readonly string $filtersFile;
    private readonly App $app;

    /** @param callable(string): string $download */
    public function __construct(callable $download)
    {
        $directory = temporaryDirectory();
        $this->channelsDirectory = "$directory/channels";
        $this->filtersFile = "$directory/filters.json";
        $this->app = new App($this->channelsDirectory, $this->filtersFile, INDEX_HTML, function (string $url) use ($download): string {
            $this->requested[] = $url;
            return $download($url);
        });
    }

    /** Serves the given fixture file for every download. */
    public static function withFixture(string $fixture): self
    {
        return new self(static fn (string $url): string => file_get_contents(FIXTURES . "/$fixture"));
    }

    /** @param array<string, string>|list<array{0: string, 1: string}> $query */
    public function get(string $path, array $query = []): Response
    {
        $pairs = array_is_list($query) ? $query : array_map(null, array_keys($query), array_values($query));
        $queryString = implode('&', array_map(
            static fn (array $pair): string => rawurlencode($pair[0]) . '=' . rawurlencode($pair[1]),
            $pairs,
        ));
        return $this->request('GET', $path, null, $queryString);
    }

    public function request(string $method, string $path, mixed $json = null, string $query = ''): Response
    {
        return $this->send($method, $path, $json === null ? '' : json_encode($json, JSON_THROW_ON_ERROR), $query);
    }

    public function send(string $method, string $path, string $body, string $query = ''): Response
    {
        $url = 'http://testserver' . $path . ($query === '' ? '' : "?$query");
        return $this->app->handle(new Request($method, $path, $query, $body, $url));
    }

    public function post(string $path, mixed $json = null): Response
    {
        return $this->request('POST', $path, $json);
    }

    public function put(string $path, mixed $json = null): Response
    {
        return $this->request('PUT', $path, $json);
    }

    public function delete(string $path): Response
    {
        return $this->request('DELETE', $path);
    }

    /** @return mixed decoded content of a stored channel file */
    public function storedItems(string $name): mixed
    {
        return json_decode(file_get_contents("$this->channelsDirectory/$name.json"), true);
    }

    /** @return mixed decoded content of the filter file */
    public function storedFilters(): mixed
    {
        return json_decode(file_get_contents($this->filtersFile), true);
    }
}

function responseJson(Response $response): mixed
{
    return json_decode($response->body, true, 512, JSON_THROW_ON_ERROR);
}

/**
 * Evaluate an XPath query with the prefixes "atom" and "itunes".
 *
 * @return list<string> text content (or attribute values) of the matched nodes
 */
function xpathValues(string $content, string $query): array
{
    $document = new DOMDocument();
    assertTrue($document->loadXML($content), 'response is not valid XML');
    $xpath = new DOMXPath($document);
    $xpath->registerNamespace('atom', 'http://www.w3.org/2005/Atom');
    $xpath->registerNamespace('itunes', 'http://www.itunes.com/dtds/podcast-1.0.dtd');
    $values = [];
    foreach ($xpath->query($query) as $node) {
        $values[] = $node->textContent;
    }
    return $values;
}

/** @return list<string> */
function entryTitles(string $content): array
{
    return xpathValues($content, '/atom:feed/atom:entry/atom:title');
}
