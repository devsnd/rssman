<?php

declare(strict_types=1);

namespace RssMan;

/** The video page could not be downloaded or parsed. */
final class YouTubeError extends \RuntimeException
{
}

/** Read title and description of YouTube videos from their watch page. */
final class YouTube
{
    public const WATCH_URL = 'https://www.youtube.com/watch?v=%s';
    public const OEMBED_URL = 'https://www.youtube.com/oembed?format=json&url=%s';
    public const THUMBNAIL_URL = 'https://i.ytimg.com/vi/%s/hqdefault.jpg';
    public const HOSTS = ['youtube.com', 'www.youtube.com', 'm.youtube.com', 'music.youtube.com'];

    /**
     * Contents of a JSON string literal, including escapes like \" and \u0026.
     * Written as an unrolled loop, so long strings don't exhaust the PCRE stack.
     */
    private const JSON_STRING = '"([^"\\\\]*+(?:\\\\.[^"\\\\]*+)*+)"';

    /** Return the video ID of a YouTube video URL, or null for other URLs. */
    public static function videoId(string $url): ?string
    {
        $parts = parse_url($url);
        if ($parts === false) {
            return null;
        }
        $host = strtolower($parts['host'] ?? '');
        $path = $parts['path'] ?? '';

        if ($host === 'youtu.be') {
            $candidate = trim($path, '/');
        } elseif (in_array($host, self::HOSTS, true)) {
            $candidate = '';
            if ($path === '/watch') {
                foreach (parseQuery($parts['query'] ?? '') as [$key, $value]) {
                    if ($key === 'v') {
                        $candidate = $value;
                        break;
                    }
                }
            } elseif (preg_match('~^/(?:shorts|live|embed)/([^/]+)/?$~D', $path, $match)) {
                $candidate = $match[1];
            }
        } else {
            return null;
        }
        return preg_match('/^[A-Za-z0-9_-]{11}$/D', $candidate) === 1 ? $candidate : null;
    }

    /**
     * @param callable(string): string $download
     * @return array{0: string, 1: string} title and description
     */
    public static function fetchTitleAndDescription(string $videoId, callable $download): array
    {
        try {
            $page = $download(sprintf(self::WATCH_URL, $videoId));
        } catch (FeedError $error) {
            throw new YouTubeError($error->getMessage(), 0, $error);
        }
        try {
            return self::parseTitleAndDescription($page, $videoId);
        } catch (YouTubeError $error) {
            // YouTube shows a bot check instead of the video to some IPs (e.g. of web hosts).
            // Its oEmbed API still works there, but only returns the title.
            return [self::fetchOEmbedTitle($videoId, $download) ?? throw $error, ''];
        }
    }

    /** @param callable(string): string $download */
    private static function fetchOEmbedTitle(string $videoId, callable $download): ?string
    {
        try {
            $response = $download(sprintf(self::OEMBED_URL, rawurlencode(sprintf(self::WATCH_URL, $videoId))));
        } catch (FeedError) {
            return null;
        }
        $title = json_decode($response, true)['title'] ?? null;
        return is_string($title) && trim($title) !== '' ? $title : null;
    }

    /** @return array{0: string, 1: string} title and description */
    public static function parseTitleAndDescription(string $html, string $videoId): array
    {
        $titlePattern = '~"videoDetails":\{"videoId":"' . preg_quote($videoId, '~') . '","title":' . self::JSON_STRING . '~';
        if (preg_match($titlePattern, $html, $title) !== 1) {
            throw new YouTubeError("Could not find the title of YouTube video $videoId");
        }
        $description = preg_match('~"shortDescription":' . self::JSON_STRING . '~', $html, $match) === 1
            ? self::decode($match[1])
            : '';
        return [self::decode($title[1]), $description];
    }

    private static function decode(string $jsonStringContents): string
    {
        $decoded = json_decode('"' . $jsonStringContents . '"', false, 512, JSON_INVALID_UTF8_SUBSTITUTE);
        return is_string($decoded) ? $decoded : $jsonStringContents;
    }
}
