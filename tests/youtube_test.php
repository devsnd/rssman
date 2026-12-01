<?php

declare(strict_types=1);

use RssMan\FeedError;
use RssMan\YouTube;
use RssMan\YouTubeError;

const VIDEO_ID = '9i5TfWLu1PU';
const VIDEO_URL = 'https://www.youtube.com/watch?v=' . VIDEO_ID;
const VIDEO_TITLE = 'Edward Snowden on AI, Sam Altman, and Palestine Audio Enhaned';
const DESCRIPTION_START = 'I was having trouble hearing what he was saying';
const THUMBNAIL = 'https://i.ytimg.com/vi/' . VIDEO_ID . '/hqdefault.jpg';
const WATCH_PAGE = 'youtube_watch_9i5TfWLu1PU.html';

/** Client with a channel "show"; downloads return the saved watch page. */
function youtubeClient(): TestClient
{
    $client = TestClient::withFixture(WATCH_PAGE);
    assertSame(201, $client->post('/channel/show')->status);
    return $client;
}

$tests = [
    'video ID is recognized in YouTube URLs' => function (): void {
        $urls = [
            'https://www.youtube.com/watch?v=' . VIDEO_ID,
            'https://youtube.com/watch?feature=share&v=' . VIDEO_ID . '&t=10s',
            'https://m.youtube.com/watch?v=' . VIDEO_ID,
            'https://music.youtube.com/watch?v=' . VIDEO_ID,
            'http://www.youtube.com/shorts/' . VIDEO_ID,
            'https://www.youtube.com/live/' . VIDEO_ID . '?si=abc',
            'https://www.youtube.com/embed/' . VIDEO_ID,
            'https://youtu.be/' . VIDEO_ID . '?si=abc',
        ];
        foreach ($urls as $url) {
            assertSame(VIDEO_ID, YouTube::videoId($url), $url);
        }
    },

    'other URLs have no video ID' => function (): void {
        $urls = [
            'https://example.com/watch?v=9i5TfWLu1PU',
            'https://www.youtube.com/watch?v=tooshort',
            'https://www.youtube.com/watch',
            'https://www.youtube.com/@channel',
            'https://notyoutube.com/watch?v=9i5TfWLu1PU',
        ];
        foreach ($urls as $url) {
            assertSame(null, YouTube::videoId($url), $url);
        }
    },

    'title and description are parsed from the page' => function (): void {
        [$title, $description] = YouTube::parseTitleAndDescription(file_get_contents(FIXTURES . '/' . WATCH_PAGE), VIDEO_ID);
        assertSame(VIDEO_TITLE, $title);
        assertTrue(str_starts_with($description, DESCRIPTION_START));
    },

    'JSON escapes are decoded' => function (): void {
        $html = '"videoDetails":{"videoId":"abcdefghijk","title":"Say \"hi\" \u0026 bye",'
            . '"shortDescription":"line 1\nline 2 \u00e9"';
        assertSame(['Say "hi" & bye', "line 1\nline 2 é"], YouTube::parseTitleAndDescription($html, 'abcdefghijk'));
    },

    'long descriptions are parsed' => function (): void {
        $description = str_repeat('word \n', 50_000);
        $html = '"videoDetails":{"videoId":"abcdefghijk","title":"T","shortDescription":"' . $description . '"';
        [, $parsed] = YouTube::parseTitleAndDescription($html, 'abcdefghijk');
        assertSame(300_000, strlen($parsed));
    },

    'parsing requires a matching video ID' => function (): void {
        assertThrows(YouTubeError::class, static fn () => YouTube::parseTitleAndDescription(file_get_contents(FIXTURES . '/' . WATCH_PAGE), 'abcdefghijk'));
    },

    'title falls back to oEmbed when the watch page is a bot check' => function (): void {
        $requested = [];
        $download = static function (string $url) use (&$requested): string {
            $requested[] = $url;
            return str_contains($url, '/oembed')
                ? json_encode(['title' => VIDEO_TITLE, 'thumbnail_url' => THUMBNAIL])
                : '<html>"playabilityStatus":{"status":"LOGIN_REQUIRED"}</html>';
        };

        assertSame([VIDEO_TITLE, ''], YouTube::fetchTitleAndDescription(VIDEO_ID, $download));
        assertSame([
            VIDEO_URL,
            'https://www.youtube.com/oembed?format=json&url=https%3A%2F%2Fwww.youtube.com%2Fwatch%3Fv%3D' . VIDEO_ID,
        ], $requested);
    },

    'page error is reported when oEmbed fails too' => function (): void {
        $download = static function (string $url): string {
            if (str_contains($url, '/oembed')) {
                throw new FeedError("Could not download $url: HTTP Error 404");
            }
            return '<html>bot check</html>';
        };
        $error = assertThrows(YouTubeError::class, static fn () => YouTube::fetchTitleAndDescription(VIDEO_ID, $download));
        assertSame('Could not find the title of YouTube video ' . VIDEO_ID, $error->getMessage());
    },

    'additem fills fields from YouTube' => function (): void {
        $client = youtubeClient();
        $response = $client->post('/channel/show/additem', ['url' => VIDEO_URL]);

        assertSame(201, $response->status);
        assertSame([VIDEO_URL], $client->requested);
        [$item] = $client->storedItems('show');
        assertSame(VIDEO_TITLE, $item['title']);
        assertTrue(str_starts_with($item['description'], DESCRIPTION_START));
        assertSame(THUMBNAIL, $item['image']);
        assertSame(VIDEO_URL, $item['url']);
    },

    'additem keeps supplied fields' => function (): void {
        $client = youtubeClient();
        $response = $client->post('/channel/show/additem', ['url' => 'https://youtu.be/' . VIDEO_ID, 'title' => 'My title']);

        assertSame(201, $response->status);
        assertSame([VIDEO_URL], $client->requested);
        [$item] = $client->storedItems('show');
        assertSame('My title', $item['title']);
        assertTrue(str_starts_with($item['description'], DESCRIPTION_START));
        assertSame(THUMBNAIL, $item['image']);
    },

    'additem does not download when all fields are supplied' => function (): void {
        $client = youtubeClient();
        $item = ['url' => VIDEO_URL, 'title' => 'T', 'description' => 'D', 'image' => 'https://example.com/i.jpg'];
        assertSame(201, $client->post('/channel/show/additem', $item)->status);
        assertSame([], $client->requested);
        assertSame('https://example.com/i.jpg', $client->storedItems('show')[0]['image']);
    },

    'YouTube download error returns 502' => function (): void {
        $client = new TestClient(static function (string $url): string {
            throw new FeedError("Could not download $url: HTTP Error 429: Too Many Requests");
        });
        $client->post('/channel/show');
        $response = $client->post('/channel/show/additem', ['url' => VIDEO_URL]);
        assertSame(502, $response->status);
        assertContains('429', responseJson($response)['detail']);
        assertSame([], $client->storedItems('show'));
    },

    'additem without title for other URLs returns 422' => function (): void {
        $client = youtubeClient();
        $response = $client->post('/channel/show/additem', ['url' => 'https://example.com/a.mp3']);
        assertSame(422, $response->status);
        assertSame([], $client->requested);
        assertSame([], $client->storedItems('show'));
    },

    'additem to unknown channel does not download' => function (): void {
        $client = youtubeClient();
        assertSame(404, $client->post('/channel/nope/additem', ['url' => VIDEO_URL])->status);
        assertSame([], $client->requested);
    },
];

return $tests;
