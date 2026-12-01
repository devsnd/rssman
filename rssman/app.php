<?php

declare(strict_types=1);

namespace RssMan;

/** Routes requests to the feed filter, saved filter and channel endpoints. */
final class App
{
    public const MAX_PATTERN_LENGTH = 500;
    public const YOUTUBE_CHANNEL_ID = '/^UC[A-Za-z0-9_-]{22}$/D';
    /** Channel page URLs like https://www.youtube.com/channel/UC.../videos?si=... */
    private const YOUTUBE_CHANNEL_URL = '~^(?i:https?://(?:www\.|m\.)?youtube\.com)/channel/(UC[A-Za-z0-9_-]{22})(?:[/?#].*)?$~D';
    private const YOUTUBE_FEED_URL = 'https://www.youtube.com/feeds/videos.xml?channel_id=%s';
    private const BOOLEAN_VALUES = [
        '1' => true, 'true' => true, 't' => true, 'yes' => true, 'y' => true, 'on' => true,
        '0' => false, 'false' => false, 'f' => false, 'no' => false, 'n' => false, 'off' => false,
    ];

    private readonly \Closure $download;

    /** @param ?callable(string): string $download replaces Feed::download (for tests) */
    public function __construct(
        private readonly string $channelsDirectory,
        private readonly string $filtersFile,
        private readonly string $indexHtml,
        ?callable $download = null,
    ) {
        $this->download = \Closure::fromCallable($download ?? [Feed::class, 'download']);
    }

    /** Configuration from the environment; defaults are relative to the repository root. */
    public static function fromEnvironment(): self
    {
        $root = dirname(__DIR__);
        return new self(
            getenv('RSSMAN_CHANNELS_DIR') ?: "$root/channels",
            getenv('RSSMAN_FILTERS_FILE') ?: "$root/filters.json",
            getenv('RSSMAN_INDEX_HTML') ?: "$root/rssman/static/index.html",
        );
    }

    public function handle(Request $request): Response
    {
        try {
            return $this->route($request);
        } catch (HttpError $error) {
            return Response::json(['detail' => $error->detail], $error->status);
        }
    }

    private function route(Request $request): Response
    {
        $method = $request->method === 'HEAD' ? 'GET' : $request->method;
        $path = $request->path;
        $channels = new Channels($this->channelsDirectory, $this->download);
        $filters = new Filters($this->filtersFile);

        if ($path === '/') {
            self::allow($method, 'GET');
            return new Response(200, (string) file_get_contents($this->indexHtml), ['Content-Type' => 'text/html; charset=utf-8']);
        }
        if ($path === '/health') {
            self::allow($method, 'GET');
            return Response::json(['status' => 'ok']);
        }
        if ($path === '/filter-rss') {
            self::allow($method, 'GET');
            return $this->filterRss($request);
        }
        if ($path === '/filter') {
            self::allow($method, 'GET', 'POST');
            return $method === 'GET'
                ? Response::json($filters->list())
                : Response::json($filters->create(self::jsonBody($request, required: true)), 201);
        }
        if (preg_match('~^/filter/([^/]+)$~D', $path, $match)) {
            self::allow($method, 'GET', 'POST', 'PUT', 'DELETE');
            $slug = self::filterSlug($match[1]);
            return match ($method) {
                'GET' => Response::json($filters->get($slug)),
                'POST', 'PUT' => Response::json($filters->update($slug, self::jsonBody($request, required: true))),
                'DELETE' => (function () use ($filters, $slug): Response {
                    $filters->delete($slug);
                    return new Response(204);
                })(),
            };
        }
        if (preg_match('~^/f/([^/]+)$~D', $path, $match)) {
            self::allow($method, 'GET');
            $filter = $filters->get(self::filterSlug($match[1]));
            return $this->filteredFeed($filter['url'], $filter['filter'], $filter['exclude'], $filter['fields'], $filter['case_sensitive'], $request->url);
        }
        if ($path === '/channel') {
            self::allow($method, 'GET');
            return Response::json($channels->list());
        }
        if (preg_match('~^/channel/([^/]+)$~D', $path, $match)) {
            self::allow($method, 'GET', 'POST', 'PUT', 'DELETE');
            $name = self::channelName($match[1]);
            return match ($method) {
                'GET' => Response::json($channels->get($name)),
                'POST' => Response::json($channels->create($name, self::jsonBody($request, required: false)), 201),
                'PUT' => Response::json($channels->update($name, self::jsonBody($request, required: true))),
                'DELETE' => (function () use ($channels, $name): Response {
                    $channels->delete($name);
                    return new Response(204);
                })(),
            };
        }
        if (preg_match('~^/channel/([^/]+)/additem$~D', $path, $match)) {
            self::allow($method, 'POST');
            $name = self::channelName($match[1]);
            return Response::json($channels->addItem($name, self::jsonBody($request, required: true)), 201);
        }
        if (preg_match('~^/(?:channel/([^/]+)/rss|c/([^/]+))$~D', $path, $match)) {
            self::allow($method, 'GET');
            $name = self::channelName($match[1] !== '' ? $match[1] : $match[2]);
            return new Response(200, $channels->rss($name, $request->url), ['Content-Type' => 'application/rss+xml; charset=utf-8']);
        }
        throw new HttpError(404, 'Not Found');
    }

    private function filterRss(Request $request): Response
    {
        $params = parseQuery($request->query);
        $last = static function (string $key) use ($params): ?string {
            $value = null;
            foreach ($params as [$name, $paramValue]) {
                if ($name === $key) {
                    $value = $paramValue;
                }
            }
            return $value;
        };

        $errors = [];
        $url = $last('url');
        if ($url === null) {
            $errors[] = fieldError('missing', ['query', 'url'], 'Field required');
        }
        $patterns = ['filter' => $last('filter'), 'exclude' => $last('exclude')];
        foreach ($patterns as $name => $pattern) {
            if ($pattern !== null && charLength($pattern) > self::MAX_PATTERN_LENGTH) {
                $errors[] = fieldError('string_too_long', ['query', $name], 'String should have at most ' . self::MAX_PATTERN_LENGTH . ' characters');
            }
        }
        $fields = [];
        foreach ($params as [$name, $value]) {
            if ($name === 'fields') {
                if (!in_array($value, Feed::FIELDS, true)) {
                    $errors[] = fieldError('literal_error', ['query', 'fields', count($fields)], "Input should be 'title' or 'description'");
                }
                $fields[] = $value;
            }
        }
        $fields = $fields ?: ['title'];
        $caseSensitive = false;
        $caseSensitiveValue = $last('case_sensitive');
        if ($caseSensitiveValue !== null) {
            $caseSensitive = self::BOOLEAN_VALUES[strtolower($caseSensitiveValue)] ?? null;
            if ($caseSensitive === null) {
                $errors[] = fieldError('bool_parsing', ['query', 'case_sensitive'], 'Input should be a valid boolean, unable to interpret input');
            }
        }
        if ($errors) {
            throw validationError($errors);
        }

        return $this->filteredFeed($url, $patterns['filter'], $patterns['exclude'], array_values(array_unique($fields)), $caseSensitive, $request->url);
    }

    /**
     * The filtered episodes are served as RSS 2.0, built like channel feeds.
     *
     * @param list<string> $fields see Feed::FIELDS
     * @param string $selfUrl URL of this response, for the feed's self link
     */
    private function filteredFeed(string $url, ?string $filter, ?string $exclude, array $fields, bool $caseSensitive, string $selfUrl): Response
    {
        $compiled = [];
        foreach (['filter' => $filter, 'exclude' => $exclude] as $name => $pattern) {
            try {
                $compiled[$name] = $pattern === null ? null : Feed::compilePattern($pattern, $caseSensitive);
            } catch (RegexError $error) {
                throw new HttpError(400, "Invalid regular expression in '$name': {$error->getMessage()}");
            }
        }

        if (!str_starts_with(strtolower($url), 'http')) {
            if (preg_match(self::YOUTUBE_CHANNEL_ID, $url) !== 1) {
                throw new HttpError(400, 'url must be an http(s) URL or a YouTube channel ID (UC...)');
            }
            $url = sprintf(self::YOUTUBE_FEED_URL, $url);
        } elseif (preg_match(self::YOUTUBE_CHANNEL_URL, $url, $match) === 1) {
            $url = sprintf(self::YOUTUBE_FEED_URL, $match[1]);
        }

        try {
            $feed = Feed::read(($this->download)($url));
            $items = Feed::filterItems($feed['items'], $compiled['filter'], $compiled['exclude'], $fields);
        } catch (InvalidUrlError $error) {
            throw new HttpError(400, $error->getMessage());
        } catch (RegexError $error) {
            throw new HttpError(400, "Regular expression failed: {$error->getMessage()}");
        } catch (FeedError $error) {
            throw new HttpError(502, $error->getMessage());
        }

        $content = Feed::buildRss($feed['title'], $feed['description'], $feed['image'], $items, $selfUrl);
        return new Response(200, $content, ['Content-Type' => 'application/rss+xml; charset=utf-8']);
    }

    private static function allow(string $method, string ...$allowed): void
    {
        if (!in_array($method, $allowed, true)) {
            throw new HttpError(405, 'Method Not Allowed');
        }
    }

    private static function channelName(string $segment): string
    {
        $name = rawurldecode($segment);
        if (!Channels::isValidName($name)) {
            throw validationError([Channels::nameError(['path', 'name'])]);
        }
        return $name;
    }

    private static function filterSlug(string $segment): string
    {
        $slug = rawurldecode($segment);
        if (!Filters::isValidSlug($slug)) {
            throw validationError([Filters::slugError(['path', 'slug'])]);
        }
        return $slug;
    }

    /** @return mixed the decoded JSON body (objects as stdClass), or null if it is empty */
    private static function jsonBody(Request $request, bool $required): mixed
    {
        $body = null;
        if (trim($request->body) !== '') {
            try {
                $body = json_decode($request->body, false, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException $error) {
                throw validationError([fieldError('json_invalid', ['body'], "JSON decode error: {$error->getMessage()}")]);
            }
        }
        if ($body === null && $required) {
            throw validationError([fieldError('missing', ['body'], 'Field required')]);
        }
        return $body;
    }
}
