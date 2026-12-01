<?php

declare(strict_types=1);

const SAVED_FEED_URL = 'https://www.youtube.com/feeds/videos.xml?channel_id=UCaTznQhurW5AaiYPbhEA-KA';
const WADING_FILTER = [
    'url' => SAVED_FEED_URL,
    'filter' => 'wading',
    'exclude' => null,
    'fields' => ['title'],
    'case_sensitive' => false,
];

function filterClient(): TestClient
{
    return TestClient::withFixture('youtube_molly_rocket.xml');
}

$tests = [
    'create, list, get and serve a filter' => function (): void {
        $client = filterClient();
        assertSame([], responseJson($client->request('GET', '/filter')));

        $response = $client->post('/filter', ['slug' => 'wading', 'url' => SAVED_FEED_URL, 'filter' => 'wading']);
        assertSame(201, $response->status);
        assertSame(['slug' => 'wading'] + WADING_FILTER, responseJson($response));
        assertSame(['wading' => WADING_FILTER], $client->storedFilters());

        $client->post('/filter', ['slug' => 'All-1', 'url' => SAVED_FEED_URL]);
        assertSame(
            ['All-1', 'wading'],
            array_column(responseJson($client->request('GET', '/filter')), 'slug'),
        );
        assertSame(['slug' => 'wading'] + WADING_FILTER, responseJson($client->request('GET', '/filter/wading')));
        assertSame([], $client->requested);

        $response = $client->request('GET', '/f/wading');
        assertSame(200, $response->status);
        assertSame('application/rss+xml; charset=utf-8', $response->headers['Content-Type']);
        assertSame([SAVED_FEED_URL], $client->requested);
        $titles = entryTitles($response->body);
        assertSame(7, count($titles));
        foreach ($titles as $title) {
            assertContains('Wading Through AI', $title);
        }
        assertSame(15, count(entryTitles($client->request('GET', '/f/All-1')->body)));
        assertSame(['http://testserver/f/wading'], xpathValues($response->body, '/rss/channel/atom:link[@rel="self"]/@href'));
    },

    'filter settings are applied like in filter-rss' => function (): void {
        $client = filterClient();
        $response = $client->post('/filter', [
            'slug' => 'molly',
            'url' => ' UCaTznQhurW5AaiYPbhEA-KA ',
            'filter' => '',
            'exclude' => 'Wading Through AI',
            'fields' => ['title', 'description', 'title'],
            'case_sensitive' => true,
        ]);
        assertSame(201, $response->status);
        assertSame(
            ['slug' => 'molly', 'url' => 'UCaTznQhurW5AaiYPbhEA-KA', 'filter' => null, 'exclude' => 'Wading Through AI', 'fields' => ['title', 'description'], 'case_sensitive' => true],
            responseJson($response),
        );
        $titles = entryTitles($client->request('GET', '/f/molly')->body);
        assertSame([SAVED_FEED_URL], $client->requested);
        assertSame(8, count($titles));
    },

    'saved YouTube channel URL is converted when serving' => function (): void {
        $client = filterClient();
        $url = 'https://www.youtube.com/channel/UCaTznQhurW5AaiYPbhEA-KA';
        $client->post('/filter', ['slug' => 'molly', 'url' => $url, 'filter' => 'wading']);
        assertSame($url, $client->storedFilters()['molly']['url']);
        assertSame(7, count(entryTitles($client->request('GET', '/f/molly')->body)));
        assertSame([SAVED_FEED_URL], $client->requested);
    },

    'create existing filter returns 409' => function (): void {
        $client = filterClient();
        $client->post('/filter', ['slug' => 'wading', 'url' => SAVED_FEED_URL]);
        assertSame(409, $client->post('/filter', ['slug' => 'wading', 'url' => 'https://example.com/other.xml'])->status);
        assertSame(SAVED_FEED_URL, $client->storedFilters()['wading']['url']);
    },

    'invalid filters are rejected' => function (): void {
        $valid = ['slug' => 'wading', 'url' => SAVED_FEED_URL];
        $invalidBodies = [
            ['url' => SAVED_FEED_URL],
            ['slug' => null] + $valid,
            ['slug' => 'with_underscore'] + $valid,
            ['slug' => 'with space'] + $valid,
            ['slug' => 'ümlaut'] + $valid,
            ['slug' => '../escape'] + $valid,
            ['slug' => str_repeat('a', 65)] + $valid,
            ['slug' => 5] + $valid,
            ['slug' => 'wading'],
            ['url' => 'ftp://example.com/feed.xml'] + $valid,
            ['url' => 'not a url'] + $valid,
            ['url' => 'UCshort'] + $valid,
            ['filter' => '(unclosed'] + $valid,
            ['exclude' => str_repeat('a', 501)] + $valid,
            ['filter' => 5] + $valid,
            ['fields' => ['author']] + $valid,
            ['fields' => 'title'] + $valid,
            ['fields' => [['title']]] + $valid,
            ['case_sensitive' => 'yes'] + $valid,
            [$valid],
        ];
        foreach ($invalidBodies as $index => $body) {
            $client = filterClient();
            assertSame(422, $client->post('/filter', $body)->status, "body $index");
            assertTrue(!file_exists($client->filtersFile), "body $index created the filter file");
        }
        $client = filterClient();
        assertSame(422, $client->send('POST', '/filter', '')->status);
        assertSame(422, $client->send('POST', '/filter', '{"slug": ')->status);
        assertTrue(!file_exists($client->filtersFile));
    },

    'update changes the given settings' => function (): void {
        $client = filterClient();
        $client->post('/filter', ['slug' => 'wading', 'url' => SAVED_FEED_URL, 'filter' => 'wading']);

        $response = $client->post('/filter/wading', ['exclude' => 'Math']);
        assertSame(200, $response->status);
        assertSame(['slug' => 'wading'] + array_replace(WADING_FILTER, ['exclude' => 'Math']), responseJson($response));
        assertSame(['wading' => array_replace(WADING_FILTER, ['exclude' => 'Math'])], $client->storedFilters());
        assertSame(6, count(entryTitles($client->request('GET', '/f/wading')->body)));

        $response = $client->put('/filter/wading', ['exclude' => null, 'case_sensitive' => true]);
        assertSame(200, $response->status);
        assertSame(array_replace(WADING_FILTER, ['case_sensitive' => true]), $client->storedFilters()['wading']);
        assertSame([], entryTitles($client->request('GET', '/f/wading')->body));
    },

    'update with slug renames and keeps the order' => function (): void {
        $client = filterClient();
        foreach (['b', 'a', 'c'] as $slug) {
            $client->post('/filter', ['slug' => $slug, 'url' => SAVED_FEED_URL]);
        }
        $response = $client->put('/filter/a', ['slug' => 'renamed', 'filter' => 'wading']);
        assertSame(200, $response->status);
        assertSame('renamed', responseJson($response)['slug']);
        assertSame(['b', 'renamed', 'c'], array_keys($client->storedFilters()));
        assertSame('wading', $client->storedFilters()['renamed']['filter']);
        assertSame(404, $client->request('GET', '/filter/a')->status);
        assertSame(404, $client->request('GET', '/f/a')->status);

        assertSame(409, $client->put('/filter/renamed', ['slug' => 'b'])->status);
        assertSame(200, $client->put('/filter/renamed', ['slug' => 'renamed'])->status);
        assertSame(['b', 'renamed', 'c'], array_keys($client->storedFilters()));
    },

    'invalid updates are rejected' => function (): void {
        $client = filterClient();
        $client->post('/filter', ['slug' => 'wading', 'url' => SAVED_FEED_URL, 'filter' => 'wading']);
        $before = file_get_contents($client->filtersFile);
        foreach ([['slug' => 'a_b'], ['url' => null], ['url' => 'nope'], ['filter' => '['], ['fields' => ['x']], ['case_sensitive' => 1], [1]] as $index => $body) {
            assertSame(422, $client->put('/filter/wading', $body)->status, "body $index");
        }
        assertSame(422, $client->send('POST', '/filter/wading', '')->status);
        assertSame($before, file_get_contents($client->filtersFile));
    },

    'delete removes the filter' => function (): void {
        $client = filterClient();
        $client->post('/filter', ['slug' => 'wading', 'url' => SAVED_FEED_URL]);
        assertSame(204, $client->delete('/filter/wading')->status);
        assertSame(404, $client->request('GET', '/filter/wading')->status);
        assertSame("{}\n", file_get_contents($client->filtersFile));
        assertSame([], responseJson($client->request('GET', '/filter')));
    },

    'numeric slugs work' => function (): void {
        $client = filterClient();
        assertSame(201, $client->post('/filter', ['slug' => '123', 'url' => SAVED_FEED_URL])->status);
        assertTrue(str_starts_with(file_get_contents($client->filtersFile), "{\n    \"123\": {"), 'numeric slug stored as object key');
        assertSame(
            [['slug' => '123'] + array_replace(WADING_FILTER, ['filter' => null])],
            responseJson($client->request('GET', '/filter')),
        );
        assertSame(200, $client->request('GET', '/f/123')->status);
        assertSame(200, $client->put('/filter/123', ['slug' => '0'])->status);
        assertSame(['0'], array_column(responseJson($client->request('GET', '/filter')), 'slug'));
    },

    'unknown filters, invalid slugs and methods' => function (): void {
        $client = filterClient();
        assertSame(404, $client->request('GET', '/filter/nope')->status);
        assertSame(404, $client->request('GET', '/f/nope')->status);
        assertSame(404, $client->put('/filter/nope', ['filter' => 'x'])->status);
        assertSame(404, $client->post('/filter/nope', ['url' => SAVED_FEED_URL])->status);
        assertSame(404, $client->delete('/filter/nope')->status);
        assertSame(422, $client->request('GET', '/filter/a_b')->status);
        assertSame(422, $client->request('GET', '/f/a%20b')->status);
        assertSame(404, $client->request('GET', '/f/a/b')->status);
        assertSame(405, $client->request('PATCH', '/filter/wading')->status);
        assertSame(405, $client->request('DELETE', '/filter')->status);
        assertSame(405, $client->request('POST', '/f/wading')->status);
        assertSame([], $client->requested);
        assertTrue(!file_exists($client->filtersFile));
    },

    'invalid filter file returns 500' => function (): void {
        foreach (['{"wading": {"url": "nope"}}', '[1]', '{"a_b": {"url": "UCaTznQhurW5AaiYPbhEA-KA"}}', '{'] as $content) {
            $client = filterClient();
            file_put_contents($client->filtersFile, $content);
            $response = $client->request('GET', '/filter');
            assertSame(500, $response->status, $content);
            assertContains('Filter file filters.json is invalid', responseJson($response)['detail']);
        }
    },
];

return $tests;
