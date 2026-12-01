<?php

declare(strict_types=1);

use RssMan\Feed;
use RssMan\FeedError;
use RssMan\InvalidUrlError;

const FEED_URL = 'https://www.youtube.com/feeds/videos.xml?channel_id=UCaTznQhurW5AaiYPbhEA-KA';

const PODCAST_RSS = <<<'XML'
    <?xml version="1.0" encoding="UTF-8"?>
    <rss version="2.0" xmlns:itunes="http://www.itunes.com/dtds/podcast-1.0.dtd"
         xmlns:atom="http://www.w3.org/2005/Atom">
      <channel>
        <title>Example Podcast</title>
        <atom:link href="https://example.com/feed.xml" rel="self" type="application/rss+xml"/>
        <itunes:author>Someone</itunes:author>
        <itunes:image href="https://example.com/artwork.jpg"/>
        <item>
          <title>Episode 1: Python</title>
          <description>All about snakes</description>
          <enclosure url="https://example.com/1.mp3" type="audio/mpeg" length="1"/>
        </item>
        <item>
          <title>Episode 2: Rust</title>
          <description>Crabs and Python bindings</description>
          <pubDate>Mon, 02 Feb 2026 10:00:00 +0100</pubDate>
          <itunes:duration>10:00</itunes:duration>
        </item>
      </channel>
    </rss>
    XML;

function feedClient(): TestClient
{
    return TestClient::withFixture('youtube_molly_rocket.xml');
}

function podcastClient(): TestClient
{
    return new TestClient(static fn (string $url): string => PODCAST_RSS);
}

$tests = [
    'index serves dashboard' => function (): void {
        $client = feedClient();
        $response = $client->get('/');
        assertSame(200, $response->status);
        assertTrue(str_starts_with($response->headers['Content-Type'], 'text/html'));
        assertContains('<title>RSSman</title>', $response->body);
        assertContains('src="https://cdn.jsdelivr.net/npm/vue@', $response->body);
        assertSame([], $client->requested);
    },

    'filter keeps only matching episodes' => function (): void {
        $client = feedClient();
        $response = $client->request(
            'GET',
            '/filter-rss',
            null,
            'url=https%3A//www.youtube.com/feeds/videos.xml%3Fchannel_id%3DUCaTznQhurW5AaiYPbhEA-KA&filter=Wading%20Through%20AI',
        );

        assertSame(200, $response->status);
        assertSame('application/rss+xml; charset=utf-8', $response->headers['Content-Type']);
        assertSame([FEED_URL], $client->requested);

        $titles = entryTitles($response->body);
        assertSame(7, count($titles));
        foreach ($titles as $title) {
            assertContains('Wading Through AI', $title);
        }
        assertTrue(in_array("What's in a Token? [Wading Through AI - Episode 11]", $titles, true));
        assertSame(['Molly Rocket'], xpathValues($response->body, '/rss/channel/title'));
    },

    'filtered feed is RSS built like channel feeds' => function (): void {
        $response = feedClient()->get('/filter-rss', ['url' => FEED_URL, 'filter' => 'Notebooks']);
        $body = $response->body;
        $video = 'https://www.youtube.com/watch?v=-vD1NisQxyY';
        $thumbnail = 'https://i2.ytimg.com/vi/-vD1NisQxyY/hqdefault.jpg';

        assertSame(['2.0'], xpathValues($body, '/rss/@version'));
        assertSame(['Molly Rocket'], xpathValues($body, '/rss/channel/title'));
        assertSame(['Molly Rocket'], xpathValues($body, '/rss/channel/description'));
        assertSame([$thumbnail], xpathValues($body, '/rss/channel/itunes:image/@href'));
        assertSame(['A Note About Notebooks'], xpathValues($body, '/rss/channel/item/title'));
        assertSame([$video], xpathValues($body, '/rss/channel/item/link'));
        assertSame([$video], xpathValues($body, '/rss/channel/item/guid'));
        assertSame([$video], xpathValues($body, '/rss/channel/item/enclosure/@url'));
        assertSame(['Thu, 12 Nov 2026 04:57:52 +0000'], xpathValues($body, '/rss/channel/item/pubDate'));
        assertSame([$thumbnail], xpathValues($body, '/rss/channel/item/itunes:image/@href'));
        assertContains('help find a US distributor for Kozo', xpathValues($body, '/rss/channel/item/description')[0]);
    },

    'filter is case-insensitive by default' => function (): void {
        $client = feedClient();
        $response = $client->get('/filter-rss', ['url' => FEED_URL, 'filter' => 'wading through ai']);
        assertSame(7, count(entryTitles($response->body)));

        $response = $client->get('/filter-rss', ['url' => FEED_URL, 'filter' => 'wading through ai', 'case_sensitive' => 'true']);
        assertSame([], entryTitles($response->body));
    },

    'filter supports regular expressions' => function (): void {
        $response = feedClient()->get('/filter-rss', ['url' => FEED_URL, 'filter' => 'Episode (5|1[01])\]']);
        $episodes = array_map(
            static fn (string $title): string => preg_match('/Episode \d+/', $title, $match) ? $match[0] : '',
            entryTitles($response->body),
        );
        assertSame(['Episode 11', 'Episode 10', 'Episode 5'], $episodes);
    },

    'regular expressions may contain the PCRE delimiter' => function (): void {
        $response = feedClient()->get('/filter-rss', ['url' => FEED_URL, 'filter' => '~|Episode 11\]']);
        assertSame(1, count(entryTitles($response->body)));
    },

    'exclude removes matching episodes' => function (): void {
        $response = feedClient()->get('/filter-rss', ['url' => FEED_URL, 'exclude' => 'Wading Through AI']);
        $titles = entryTitles($response->body);
        assertSame(8, count($titles));
        foreach ($titles as $title) {
            assertTrue(!str_contains($title, 'Wading Through AI'));
        }
    },

    'filter and exclude combined' => function (): void {
        $response = feedClient()->get('/filter-rss', ['url' => FEED_URL, 'filter' => 'Wading Through AI', 'exclude' => 'Math']);
        $titles = entryTitles($response->body);
        assertSame(6, count($titles));
        assertTrue(!in_array('What Is AI Doing to Math? [Wading Through AI - Episode 10]', $titles, true));
    },

    'fields selects matched elements' => function (): void {
        $client = feedClient();
        // "Kozo" only appears in the description of one video.
        $response = $client->get('/filter-rss', ['url' => FEED_URL, 'filter' => 'kozo']);
        assertSame([], entryTitles($response->body));

        $response = $client->get('/filter-rss', ['url' => FEED_URL, 'filter' => 'kozo', 'fields' => 'description']);
        assertSame(['A Note About Notebooks'], entryTitles($response->body));

        $response = $client->get('/filter-rss', [
            ['url', FEED_URL],
            ['filter', 'kozo|Episode 11'],
            ['fields', 'title'],
            ['fields', 'description'],
        ]);
        assertSame(2, count(entryTitles($response->body)));
    },

    'without filters all episodes are returned' => function (): void {
        $response = feedClient()->get('/filter-rss', ['url' => FEED_URL]);
        assertSame(15, count(entryTitles($response->body)));
    },

    'invalid regex returns 400' => function (): void {
        $client = feedClient();
        $response = $client->get('/filter-rss', ['url' => FEED_URL, 'filter' => '(unclosed']);
        assertSame(400, $response->status);
        assertContains('filter', responseJson($response)['detail']);
        assertSame([], $client->requested);
    },

    'invalid field returns 422' => function (): void {
        $response = feedClient()->get('/filter-rss', ['url' => FEED_URL, 'fields' => 'author']);
        assertSame(422, $response->status);
        assertSame('fields', responseJson($response)['detail'][0]['loc'][1]);
    },

    'invalid boolean returns 422' => function (): void {
        $response = feedClient()->get('/filter-rss', ['url' => FEED_URL, 'case_sensitive' => 'maybe']);
        assertSame(422, $response->status);
    },

    'too long pattern returns 422' => function (): void {
        $response = feedClient()->get('/filter-rss', ['url' => FEED_URL, 'filter' => str_repeat('ä', 501)]);
        assertSame(422, $response->status);
    },

    'missing url returns 422' => function (): void {
        $response = feedClient()->get('/filter-rss', ['filter' => 'x']);
        assertSame(422, $response->status);
        assertSame(['query', 'url'], responseJson($response)['detail'][0]['loc']);
    },

    'download error returns 502' => function (): void {
        $client = new TestClient(static function (string $url): string {
            throw new FeedError('Could not download https://example.com: HTTP Error 404: Not Found');
        });
        $response = $client->get('/filter-rss', ['url' => FEED_URL]);
        assertSame(502, $response->status);
        assertContains('404', responseJson($response)['detail']);
    },

    'non-XML response returns 502' => function (): void {
        $client = new TestClient(static fn (string $url): string => '<html><body>not a feed');
        assertSame(502, $client->get('/filter-rss', ['url' => FEED_URL])->status);
    },

    'XML that is not a feed returns 502' => function (): void {
        $client = new TestClient(static fn (string $url): string => '<html><body>not a feed</body></html>');
        $response = $client->get('/filter-rss', ['url' => FEED_URL]);
        assertSame(502, $response->status);
        assertContains('not an RSS or Atom feed', responseJson($response)['detail']);
    },

    'download rejects non-http URLs' => function (): void {
        foreach (['file:///etc/passwd', 'ftp://example.com/feed.xml', 'example.com/feed.xml', 'http://'] as $url) {
            assertThrows(InvalidUrlError::class, static fn () => Feed::download($url));
        }
    },

    'non-http URL returns 400' => function (): void {
        $response = (new TestClient(static fn (string $url): string => ''))->get('/filter-rss', ['url' => 'file:///etc/passwd']);
        assertSame(400, $response->status);
    },

    'YouTube channel ID is expanded to feed URL' => function (): void {
        $client = feedClient();
        $response = $client->get('/filter-rss', ['url' => 'UCaTznQhurW5AaiYPbhEA-KA', 'filter' => 'Wading Through AI']);
        assertSame(200, $response->status);
        assertSame([FEED_URL], $client->requested);
        assertSame(7, count(entryTitles($response->body)));
    },

    'YouTube channel URL is converted to feed URL' => function (): void {
        $urls = [
            'https://www.youtube.com/channel/UCaTznQhurW5AaiYPbhEA-KA',
            'https://www.youtube.com/channel/UCaTznQhurW5AaiYPbhEA-KA/',
            'https://www.youtube.com/channel/UCaTznQhurW5AaiYPbhEA-KA/videos',
            'https://youtube.com/channel/UCaTznQhurW5AaiYPbhEA-KA?si=abc',
            'http://m.youtube.com/channel/UCaTznQhurW5AaiYPbhEA-KA',
            'HTTPS://WWW.YouTube.com/channel/UCaTznQhurW5AaiYPbhEA-KA',
        ];
        foreach ($urls as $url) {
            $client = feedClient();
            $response = $client->get('/filter-rss', ['url' => $url, 'filter' => 'Wading Through AI']);
            assertSame(200, $response->status, $url);
            assertSame([FEED_URL], $client->requested, $url);
            assertSame(7, count(entryTitles($response->body)));
        }
    },

    'other YouTube URLs are fetched unchanged' => function (): void {
        $urls = [
            'https://www.youtube.com/channel/UCtooShort',
            'https://www.youtube.com/channel/UCaTznQhurW5AaiYPbhEA-KAx',
            'https://www.youtube.com/user/UCaTznQhurW5AaiYPbhEA-KA',
            'https://evil.example/www.youtube.com/channel/UCaTznQhurW5AaiYPbhEA-KA',
            'https://www.youtube.com.evil.example/channel/UCaTznQhurW5AaiYPbhEA-KA',
        ];
        foreach ($urls as $url) {
            $client = feedClient();
            $client->get('/filter-rss', ['url' => $url]);
            assertSame([$url], $client->requested);
        }
    },

    'invalid YouTube channel ID returns 400' => function (): void {
        foreach (['UCtooShort', 'not-a-channel', 'UCaTznQhurW5AaiYPbhEA-KA&x=1', "UCaTznQhurW5AaiYPbhEA-KA\n", ''] as $value) {
            $client = feedClient();
            $response = $client->get('/filter-rss', ['url' => $value]);
            assertSame(400, $response->status, var_export($value, true));
            assertContains('YouTube channel ID', responseJson($response)['detail']);
            assertSame([], $client->requested);
        }
    },

    'filter RSS podcast feed' => function (): void {
        $response = podcastClient()->get('/filter-rss', ['url' => 'https://example.com/feed.xml', 'filter' => 'python']);
        $body = $response->body;

        assertSame(['Episode 1: Python'], entryTitles($body));
        assertSame(['Example Podcast'], xpathValues($body, '/rss/channel/title'));
        assertSame(['https://example.com/1.mp3'], xpathValues($body, '//item/enclosure/@url'));
        assertSame(['audio/mpeg'], xpathValues($body, '//item/enclosure/@type'));
        assertSame(['All about snakes'], xpathValues($body, '//item/description'));
        assertSame(['https://example.com/artwork.jpg'], xpathValues($body, '/rss/channel/itunes:image/@href'));
    },

    'filter RSS podcast feed by description' => function (): void {
        $response = podcastClient()->get('/filter-rss', [
            'url' => 'https://example.com/feed.xml',
            'filter' => 'Crabs',
            'fields' => 'description',
            'case_sensitive' => 'true',
        ]);
        assertSame(['Episode 2: Rust'], entryTitles($response->body));
        // Without a link or enclosure there is no URL.
        assertSame([], xpathValues($response->body, '//item/link | //item/guid | //item/enclosure'));
        assertSame(['Mon, 02 Feb 2026 10:00:00 +0100'], xpathValues($response->body, '//item/pubDate'));
    },

    'self link points to the filtered feed' => function (): void {
        $response = feedClient()->get('/filter-rss', ['url' => FEED_URL, 'filter' => 'Wading']);
        $selfUrl = 'http://testserver/filter-rss?url=' . rawurlencode(FEED_URL) . '&filter=Wading';
        assertSame([$selfUrl], xpathValues($response->body, '/rss/channel/atom:link[@rel="self"]/@href'));
        assertSame([$selfUrl], xpathValues($response->body, '/rss/channel/link'));
    },

    'output is converted to UTF-8' => function (): void {
        $latin1 = mb_convert_encoding(str_replace('UTF-8', 'ISO-8859-1', PODCAST_RSS), 'ISO-8859-1', 'UTF-8');
        $latin1 = str_replace('Episode 1: Python', "Episode 1: Python f\xFCr alle", $latin1);
        $client = new TestClient(static fn (string $url): string => $latin1);
        $response = $client->get('/filter-rss', ['url' => 'https://example.com/feed.xml', 'filter' => 'für']);
        assertSame(['Episode 1: Python für alle'], entryTitles($response->body));
    },

    'unparsable dates are left out' => function (): void {
        $items = Feed::read(str_replace('Mon, 02 Feb 2026 10:00:00 +0100', 'someday', PODCAST_RSS))['items'];
        assertSame([null, null], array_column($items, 'added'));
    },

    'external entities are not loaded' => function (): void {
        $xxe = '<?xml version="1.0"?><!DOCTYPE rss [<!ENTITY x SYSTEM "file:///etc/passwd">]>'
            . '<rss><channel><item><title>a &x;</title></item></channel></rss>';
        $feed = Feed::read($xxe);
        assertTrue(!str_contains(json_encode($feed), 'root:'), 'file contents leaked');
    },
];

return $tests;
